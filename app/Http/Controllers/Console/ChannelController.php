<?php

declare(strict_types=1);

namespace App\Http\Controllers\Console;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Channels\Models\Channel;
use App\Domains\Channels\Services\AssistantChannelService;
use App\Domains\Channels\Services\ChannelWebhookSyncOutcome;
use App\Http\Controllers\Concerns\PresentsChannels;
use App\Http\Controllers\Controller;
use App\Http\DataTable\DataTable;
use App\Http\Requests\Console\ChannelRequest;
use Fapost\Foundation\Quota\Exceptions\RecordLimitReachedException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Channels on the Inertia console: the assistant's list, the form for a channel, rotating its webhook hash and
 * deleting it.
 *
 * {@see AssistantChannelService} bounds every read by the tenant and the assistant in the URL; the writes are the
 * channel domain's, which checks the channel limit and keeps the webhook routing and the provider's webhook in step.
 *
 * Secrets never reach the browser: a channel's token and secret token are not in any prop, and the edit form shows
 * them empty (an empty field keeps what is stored). The webhook hash is shown on the edit page and, once, after a
 * rotation, to the one who may rotate.
 *
 * The provider is called while the channel is saved, and a write never fails on its refusal: the record is stored, the
 * outcome of the registration is stored on it (shown in the list, with an action to register again), and a deregister
 * refusal is noted for the request in {@see ChannelWebhookSyncOutcome}. The toast is worded from that outcome with a
 * fixed text, never from an exception: its message can carry the request URL, and with it the bot's token.
 */
final class ChannelController extends Controller
{
    use PresentsChannels;

    public function __construct(
        private readonly AssistantChannelService $channels,
        private readonly CurrentAssistantInterface $assistant,
        private readonly ChannelWebhookSyncOutcome $outcome,
    ) {
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Channel::class);

        $assistant = $this->assistant->get();
        $limit     = $this->channels->limit();
        $probe     = $this->channels->abilityProbe($assistant);
        $table     = new DataTable(
            sortable: ['type', 'is_active', 'updated_at'],
            searchable: [],
            defaultSort: '-updated_at',
        );

        return Inertia::render('Console/Channels/Index', [
            'table' => $table->respond(
                $request,
                $this->channels->query($assistant),
                fn (Channel $channel): array => $this->channelRow($channel, $this->url(...)),
            ),
            'limit' => [
                'reached' => $limit->reached,
                'hint'    => $limit->reached && null !== $limit->limit
                    ? trans('staff.channels.limit.hint', ['current' => $limit->current, 'limit' => $limit->limit])
                    : null,
            ],
            'can' => [
                // The policy lets an administrator through whatever the limit says, so the limit is asked on its own.
                'create' => Gate::allows('create', [Channel::class, $assistant]) && ! $limit->reached,
                'update' => Gate::allows('update', $probe),
                'delete' => Gate::allows('delete', $probe),
                'rotate' => Gate::allows('rotateWebhook', $probe),
            ],
            'urls' => [
                'index'  => $this->url('index'),
                'create' => $this->url('create'),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', [Channel::class, $this->assistant->get()]);

        // The page is closed at the limit, but only on opening: a form opened below it that is saved after another
        // request took the last slot still reaches the service, which refuses with a message.
        abort_if($this->channels->limit()->reached, HttpResponse::HTTP_FORBIDDEN);

        return Inertia::render('Console/Channels/Create', [
            ...$this->channelFormOptions(),
            'urls' => [
                'index'  => $this->url('index'),
                'submit' => $this->url('store'),
            ],
        ]);
    }

    public function store(ChannelRequest $request): RedirectResponse
    {
        try {
            $channel = $this->channels->create($this->assistant->get(), $request->fields());
        } catch (RecordLimitReachedException $exception) {
            Inertia::flash('error', trans('console.channels.limit_reached') . '. ' . $exception->getMessage());

            return redirect()->back(fallback: $this->url('index'));
        }

        return $channel->webhookRegistrationFailed()
            ? $this->backToIndex(trans('console.channels.provider_failed.saved'), 'error')
            : $this->backToIndex(trans('console.channels.created'));
    }

    /*
     * Route parameters reach an action by position, not by name, so `$assistantKey` (the assistant in the URL, already
     * resolved by the console stack) has to be declared ahead of `$record`.
     */
    public function edit(string $assistantKey, string $record): Response
    {
        $channel = $this->channels->findFor($this->assistant->get(), $record);

        Gate::authorize('update', $channel);
        $this->abortIfUnavailable($channel);

        return Inertia::render('Console/Channels/Edit', [
            'channel' => $this->editableChannel($channel, $this->url('register-webhook', ['record' => $channel->getKey()])),
            ...$this->channelFormOptions(),
            'urls' => [
                'index'  => $this->url('index'),
                'submit' => $this->url('update', ['record' => $channel->getKey()]),
            ],
        ]);
    }

    public function update(ChannelRequest $request, string $assistantKey, string $record): RedirectResponse
    {
        $channel = $this->channels->findFor($this->assistant->get(), $record);
        $this->abortIfUnavailable($channel);
        $updated = $this->channels->update($channel, $request->fields());

        // Switching a channel off deregisters its webhook, which is another thing to check than a rejected token.
        if ($this->outcome->deregisterFailed((string) $updated->getKey())) {
            return $this->backToIndex(trans('console.channels.provider_failed.deactivated'), 'error');
        }

        return $updated->webhookRegistrationFailed()
            ? $this->backToIndex(trans('console.channels.provider_failed.saved'), 'error')
            : $this->backToIndex(trans('console.channels.updated'));
    }

    public function rotateWebhook(string $assistantKey, string $record): RedirectResponse
    {
        // Rotating shows the new hash, so seeing channels is required too, not only the rotation permission.
        Gate::authorize('viewAny', Channel::class);

        $channel = $this->channels->findFor($this->assistant->get(), $record);

        Gate::authorize('rotateWebhook', $channel);
        $this->abortIfUnavailable($channel);

        $rotated = $this->channels->rotateWebhookHash($channel);

        if ($rotated->webhookRegistrationFailed()) {
            return $this->backToList(trans('console.channels.provider_failed.rotated'), 'error');
        }

        // The new hash is shown, as the Filament action showed it; only someone who may rotate gets here.
        return $this->backToList(trans('console.channels.rotated', ['hash' => $rotated->webhook_public_hash]));
    }

    public function registerWebhook(string $assistantKey, string $record): RedirectResponse
    {
        $channel = $this->channels->findFor($this->assistant->get(), $record);

        Gate::authorize('update', $channel);
        $this->abortIfUnavailable($channel);

        if (! $channel->is_active) {
            return $this->backToList(trans('console.channels.register_webhook.inactive'), 'error');
        }

        return $this->channels->reregisterWebhook($channel)->webhookRegistrationFailed()
            ? $this->backToList(trans('console.channels.register_webhook.failed'), 'error')
            : $this->backToList(trans('console.channels.register_webhook.done'));
    }

    public function destroy(Request $request, string $assistantKey, string $record): RedirectResponse
    {
        $channel = $this->channels->findFor($this->assistant->get(), $record);

        Gate::authorize('delete', $channel);

        $staffUserId = $request->user()?->getAuthIdentifier();

        $this->channels->delete($channel, null === $staffUserId ? null : (string) $staffUserId);

        return $this->outcome->deregisterFailed((string) $channel->getKey())
            ? $this->backToList(trans('console.channels.provider_failed.deleted'), 'error')
            : $this->backToList(trans('console.channels.deleted'));
    }

    /**
     * After a form: the list, as it opens by default. The message is Inertia flash data, so it reaches the toast once
     * and is not kept in the browser's history.
     *
     * @param  'success'|'error'  $kind
     */
    private function backToIndex(string $message, string $kind = 'success'): RedirectResponse
    {
        Inertia::flash($kind, $message);

        return redirect()->to($this->url('index'));
    }

    /**
     * After a change made from the list: the list the user was on, with its sort and page (the referer), or the
     * default list when there is none.
     *
     * @param  'success'|'error'  $kind
     */
    private function backToList(string $message, string $kind = 'success'): RedirectResponse
    {
        Inertia::flash($kind, $message);

        return redirect()->back(fallback: $this->url('index'));
    }

    /**
     * A relative URL of one of this screen's routes, inside the current assistant's console.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function url(string $action, array $parameters = []): string
    {
        return route('console.channels.' . $action, ['assistant' => (string) $this->assistant->get()->getKey(), ...$parameters], false);
    }
}
