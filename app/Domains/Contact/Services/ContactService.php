<?php

declare(strict_types=1);

namespace App\Domains\Contact\Services;

use App\Domains\Audit\Contracts\AuditTrailInterface;
use App\Domains\Audit\DTOs\AuditRecord;
use App\Domains\Audit\Enums\AuditAction;
use App\Domains\Contact\Contracts\ContactServiceInterface;
use App\Domains\Contact\Events\ContactCreated;
use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Contact\Models\Contact;
use App\Infrastructure\Erasure\Contracts\OwnerErasureInterface;
use App\Infrastructure\Erasure\ErasureOwner;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Contact service.
 *
 * Provides idempotent creation of contacts and (contact, channel) link records, handling concurrent writes
 * via unique constraint violation fallback.
 */
final readonly class ContactService implements ContactServiceInterface
{
    public function __construct(
        private Dispatcher $events,
        private ConnectionResolverInterface $connections,
        private AuditTrailInterface $audit,
        private OwnerErasureInterface $erasure,
    ) {
    }

    /**
     * Find an existing contact by (tenant, platform, external id) or create it.
     *
     * @param  array<string, mixed>  $meta
     */
    public function findOrCreate(
        string $tenantId,
        string $platform,
        string $externalId,
        array $meta = [],
        ?string $defaultLanguage = null,
    ): Contact {
        try {
            $contact = Contact::query()->firstOrCreate(
                [
                    'tenant_id'   => $tenantId,
                    'platform'    => $platform,
                    'external_id' => $externalId,
                ],
                [
                    'meta'       => $meta,
                    'attributes' => [],
                    'language'   => $defaultLanguage ?: 'en',
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $contact = Contact::query()
                ->where('tenant_id', $tenantId)
                ->where('platform', $platform)
                ->where('external_id', $externalId)
                ->firstOrFail();
        }

        if ($contact->wasRecentlyCreated) {
            $this->events->dispatch(new ContactCreated($tenantId, (string) $contact->getKey(), $contact->platform, (string) $contact->language));
        }

        return $contact;
    }

    /**
     * Find or create the (contact_id, channel_id) linkage record and update last interaction time.
     */
    public function findOrCreateChannelContact(Contact $contact, string $channelId): ChannelContact
    {
        try {
            $channelContact = ChannelContact::query()->firstOrCreate(
                [
                    'contact_id' => $contact->id,
                    'channel_id' => $channelId,
                ],
                [
                    'last_interaction_at' => now(),
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $channelContact = ChannelContact::query()
                ->where('contact_id', $contact->id)
                ->where('channel_id', $channelId)
                ->firstOrFail();
        }

        if (! $channelContact->wasRecentlyCreated) {
            $channelContact->last_interaction_at = now();
            $channelContact->save();
        }

        return $channelContact;
    }

    public function updateAttributes(string $contactId, array $attributes): Contact
    {
        $contact = $this->findById($contactId);
        $current = $contact->attributes ?? [];

        if (! is_array($current)) {
            $current = [];
        }

        $contact->forceFill([
            'attributes' => array_replace($current, $attributes),
        ])->save();

        return $contact;
    }

    public function rememberPhone(Contact $contact, string $phone): Contact
    {
        $meta = is_array($contact->meta) ? $contact->meta : [];

        if (($meta['phone'] ?? null) === $phone) {
            return $contact;
        }

        $contact->forceFill(['meta' => [...$meta, 'phone' => $phone]])->save();

        return $contact;
    }

    public function findById(string $contactId): Contact
    {
        return Contact::query()->findOrFail($contactId);
    }

    public function updateLanguage(string $contactId, string $language): Contact
    {
        Contact::query()->whereKey($contactId)->update([
            'language' => $language,
        ]);

        return $this->findById($contactId);
    }

    /**
     * The erasure is recorded and its snapshot taken in this transaction, before the delete (the contact's sessions,
     * logs and history go with the row), and the job runs once it commits. The audit entry names the contact by the tail
     * of its id, never by its name or phone. The transaction is repeated on a deadlock: the persist job's foreign-key
     * checks lock the same rows in another order.
     */
    public function delete(Contact $contact, ?string $staffUserId = null, ?string $assistantId = null): void
    {
        $this->connections->connection()->transaction(function () use ($contact, $staffUserId, $assistantId): void {
            $this->erasure->begin(ErasureOwner::contact((string) $contact->getKey()), $staffUserId);

            $this->audit->record(new AuditRecord(
                action: AuditAction::ContactDeleted,
                subject: $contact,
                // The tail of the ULID is its random part (the head is the time), so it tells contacts apart.
                subjectLabel: 'Contact · ' . mb_substr((string) $contact->getKey(), -8),
                assistantId: $assistantId,
            ));

            $contact->delete();
        }, attempts: 3);
    }
}
