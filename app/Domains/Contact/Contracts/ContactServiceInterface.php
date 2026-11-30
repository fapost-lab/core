<?php

declare(strict_types=1);

namespace App\Domains\Contact\Contracts;

use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Contact\Models\Contact;

interface ContactServiceInterface
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function findOrCreate(
        string $tenantId,
        string $platform,
        string $externalId,
        array $meta = [],
        ?string $defaultLanguage = null,
    ): Contact;

    /**
     * Find or create a (contact, channel) link record and update last interaction timestamp.
     */
    public function findOrCreateChannelContact(Contact $contact, string $channelId): ChannelContact;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateAttributes(string $contactId, array $attributes): Contact;

    public function updateLanguage(string $contactId, string $language): Contact;

    /**
     * Remember a phone the contact shared about themselves; a no-op when it is already stored.
     */
    public function rememberPhone(Contact $contact, string $phone): Contact;

    public function findById(string $contactId): Contact;

    /**
     * Deletes the contact and erases its conversations, files, sessions and logs in every assistant and channel; the
     * erasure runs on the queue once the deletion commits. Audited by the contact's id only.
     *
     * @param  string|null  $assistantId  the assistant whose console the deletion was made from, for the audit entry
     */
    public function delete(Contact $contact, ?string $staffUserId = null, ?string $assistantId = null): void;
}
