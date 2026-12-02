<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Conversation\Capture\ConversationCaptureFactory;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\Enums\MessageOrigin;
use App\Domains\Flow\Contracts\MessageSenderInterface;
use App\Domains\Flow\Enums\SendMessageContentType;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Support\CallbackDataCodec;
use App\Domains\Forms\Services\FormLinkUrls;
use App\Domains\Media\Contracts\MediaDispatcherInterface;
use App\Domains\Media\DTO\DispatchResult;
use App\Domains\Media\DTO\PublicMediaLink;
use App\Domains\Media\Exceptions\MediaDeletedException;
use App\Domains\Media\Exceptions\MediaNotFoundException;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Media\Services\DeliveryKind;
use App\Domains\Messaging\OutboundVolumeGate;
use Fapost\Foundation\Flow\Enums\KeyboardMode;
use Fapost\Foundation\Media\DTO\UploadContext;
use Fapost\Foundation\Messaging\Button;
use Fapost\Foundation\Messaging\ButtonAction;
use Fapost\Foundation\Messaging\ButtonSet;
use Fapost\Foundation\Messaging\DeliveryResult;
use Fapost\Foundation\Messaging\MessagePayload;
use Fapost\Foundation\Messaging\MessageSenderInterface as OutboundMessageSenderInterface;
use Fapost\Foundation\Messaging\OutboundMessage;
use InvalidArgumentException;
use RuntimeException;

final readonly class FlowMessageSender implements MessageSenderInterface
{
    public function __construct(
        private OutboundMessageSenderInterface $sender,
        private MediaDispatcherInterface $mediaDispatcher,
        private ConversationLoggerInterface $conversationLogger,
        private ConversationCaptureFactory $captureFactory,
        private OutboundVolumeGate $volumeGate,
    ) {
    }

    public function send(string $tenantId, string $contactId, string $sessionId, array $payload): string
    {
        $session = FlowSession::query()
            ->select(['id', 'assistant_id'])
            ->find($sessionId);

        if (! $session instanceof FlowSession) {
            throw new RuntimeException("Flow session '{$sessionId}' was not found.");
        }

        $channelContact = ContactDeliveryChannel::query($contactId, (string)$session->assistant_id)
            ->select('channel_contacts.*')
            ->with(['channel', 'contact'])
            ->first();

        if (
            ! $channelContact instanceof ChannelContact
            || ! $channelContact->channel instanceof Channel
            || null === $channelContact->contact
        ) {
            throw new RuntimeException("No active delivery channel found for contact '{$contactId}'.");
        }

        $channel = $channelContact->channel;
        $chatId  = (string)$channelContact->contact->external_id;

        $contentType = SendMessageContentType::from((string)$payload['content_type']);
        $publicLink  = null;

        if ($contentType->requiresMediaUrl()) {
            // The upload below may deliver the message itself (Telegram, cache miss) and never reach
            // MessageSender, so the unit is spent first. Under the message's own key: when the send does
            // go on to MessageSender, the operator sees the same unit again and counts it once.
            $this->volumeGate->admitKey($this->idempotencyKey($sessionId, $payload));

            $media                       = $this->resolveMedia($payload, $tenantId);
            $dispatch                    = $this->dispatchMedia($media, $payload, $channel, $chatId);
            $payload['provider_file_id'] = $dispatch->providerFileId;
            // The upload chose its method by the file's format, not by the node's type; a cached id must go out the same way.
            $payload['media_payload_type'] = DeliveryKind::payloadType($dispatch->providerKind, (string)($media->blob->mime_type ?? ''));
            $publicLink                    = $dispatch->publicLink;

            if ($dispatch->alreadyDelivered) {
                // Upload-as-send (Telegram cache miss): the media dispatcher already
                // delivered the bytes and this path never reaches MessageSender, so
                // capture the transcript here rather than lose the outbound message.
                $message = $this->buildOutboundMessage($tenantId, $contactId, $sessionId, (string)$session->assistant_id, $channel, $chatId, $payload, $contentType, $publicLink);
                $this->captureOutbound($message, $dispatch->deliveredMessageId);

                return $dispatch->deliveredMessageId ?? 'default';
            }
        }

        $message = $this->buildOutboundMessage($tenantId, $contactId, $sessionId, (string)$session->assistant_id, $channel, $chatId, $payload, $contentType, $publicLink);

        // Delivered through MessageSender, which owns the outbound transcript capture.
        $result = $this->sender->send($message);

        if (! $result->sent) {
            throw new RuntimeException($result->error ?? 'Failed to send outbound flow message.');
        }

        return $result->providerMessageId ?? 'default';
    }

    /**
     * The delivery key: the session, the sending node and the caller's key for this message. Both payload fields are
     * required — a default would give every message of a session one key, and MessageSender would drop all but the
     * first as duplicates.
     *
     * @param  array<string, mixed>  $payload
     */
    private function idempotencyKey(string $sessionId, array $payload): string
    {
        $nodeId = $payload['node_id'] ?? null;
        $key    = $payload['idempotency_key'] ?? null;

        if (! is_string($nodeId) || '' === $nodeId || ! is_string($key) || '' === $key) {
            throw new InvalidArgumentException('A flow message needs a non-empty node_id and idempotency_key in its payload.');
        }

        return "{$sessionId}:{$nodeId}:{$key}";
    }

    /**
     * Assemble the outbound envelope, embedding the transcript-capture context
     * (contact/assistant identity, origin) in metadata — OutboundMessage carries
     * no identity of its own, so the builder passes it down for MessageSender /
     * the already-delivered capture below (spec §7.2). A text carrying a hosted
     * form link also gets `transcript_text` with the link's token masked: the
     * token is the link's only credential, and the transcript must not keep it.
     *
     * @param  array<string, mixed>  $payload
     */
    private function buildOutboundMessage(
        string $tenantId,
        string $contactId,
        string $sessionId,
        string $assistantId,
        Channel $channel,
        string $chatId,
        array $payload,
        SendMessageContentType $contentType,
        ?PublicMediaLink $publicLink = null,
    ): OutboundMessage {
        $messagePayload = $this->toMessagePayload($payload, $contentType, $publicLink);
        $transcriptText = FormLinkUrls::redact($messagePayload->text);

        return new OutboundMessage(
            idempotencyKey: $this->idempotencyKey($sessionId, $payload),
            tenantId: $tenantId,
            channelId: (string)$channel->getKey(),
            channelType: $channel->type,
            chatId: $chatId,
            payload: $messagePayload,
            metadata: [
                'flow_session_id' => $sessionId,
                'parse_mode'      => 'HTML',
                'contact_id'      => $contactId,
                'assistant_id'    => $assistantId,
                'origin'          => MessageOrigin::Flow->value,
                'origin_ref'      => [
                    'flow_session_id' => $sessionId,
                    'node_id'         => $payload['node_id'] ?? null,
                ],
            ] + ($transcriptText !== $messagePayload->text ? ['transcript_text' => $transcriptText] : []),
        );
    }

    /**
     * Record an upload-as-send outbound message in the transcript. Used only for
     * the media path that bypasses MessageSender (which owns capture for every
     * other outbound). The binding is scoped so the tenant-aware logger is rebuilt
     * per job rather than shared across them.
     */
    private function captureOutbound(OutboundMessage $message, ?string $deliveredMessageId): void
    {
        $entry = $this->captureFactory->forOutbound(
            $message,
            new DeliveryResult(sent: true, providerMessageId: $deliveredMessageId),
        );

        if (null !== $entry) {
            $this->conversationLogger->log($entry);
        }
    }

    /**
     * Load the media file referenced by the node payload.
     *
     * Queries MediaFile directly with tenantId to avoid a scoped-in-singleton
     * dependency issue: FlowMessageSender is a singleton while MediaService is scoped.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveMedia(array $payload, string $tenantId): MediaFile
    {
        $mediaFileId = is_string($payload['media_file_id'] ?? null) ? $payload['media_file_id'] : null;

        if (null === $mediaFileId) {
            throw new RuntimeException('Media send payload missing media_file_id.');
        }

        $media = MediaFile::query()
            ->withTrashed()
            ->where('tenant_id', $tenantId)
            ->whereKey($mediaFileId)
            ->first();

        if (! $media instanceof MediaFile) {
            throw MediaNotFoundException::forId($mediaFileId);
        }

        if (null !== $media->deleted_at) {
            throw MediaDeletedException::forId($mediaFileId);
        }

        return $media;
    }

    /**
     * Resolve the provider-side file through the dispatcher.
     *
     * For upload-as-send providers (Telegram cache miss) the dispatcher returns
     * `alreadyDelivered = true` — the bytes were shipped to the recipient as part of
     * the upload and the sender pipeline must skip its own send.
     *
     * @param  array<string, mixed>  $payload
     */
    private function dispatchMedia(MediaFile $media, array $payload, Channel $channel, string $chatId): DispatchResult
    {
        $caption = is_string($payload['caption'] ?? null) ? $payload['caption'] : null;

        return $this->mediaDispatcher->ensureUploadedToChannel(
            media: $media,
            channel: $channel,
            context: new UploadContext(targetChatId: $chatId, caption: $caption),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function toMessagePayload(array $payload, SendMessageContentType $contentType, ?PublicMediaLink $publicLink = null): MessagePayload
    {
        if (null !== $publicLink && $contentType->requiresMediaUrl()) {
            return $this->toLinkPayload($payload, $contentType, $publicLink);
        }

        $mediaPayloadType = $payload['media_payload_type'] ?? null;

        if ($contentType->requiresMediaUrl() && is_string($mediaPayloadType)) {
            return $this->toFileIdPayload($payload, $mediaPayloadType);
        }

        return match ($contentType) {
            SendMessageContentType::Text => new MessagePayload(
                type: 'text',
                text: (string)($payload['text'] ?? ''),
            ),
            SendMessageContentType::TextWithKeyboard => new MessagePayload(
                type: 'keyboard',
                text: (string)($payload['text'] ?? ''),
                buttons: $this->buildButtons(
                    buttons: is_array($payload['buttons'] ?? null) ? $payload['buttons'] : [],
                    keyboardMode: KeyboardMode::from((string)$payload['keyboard_mode']),
                    sessionId: (string)$payload['session_id'],
                ),
            ),
            // Media content types leave through toFileIdPayload; send() always sets a media payload type for them.
            SendMessageContentType::Image,
            SendMessageContentType::Document,
            SendMessageContentType::Video,
            SendMessageContentType::Voice => throw new RuntimeException('Media send payload has no media payload type.'),
        };
    }

    /**
     * A cached or just-minted file id, sent by the message type resolved in send(): the kind the provider stored it as, or the one its format dictates when no kind is stored ({@see DeliveryKind::payloadType()}), whatever the node says.
     *
     * @param  array<string, mixed>  $payload
     */
    private function toFileIdPayload(array $payload, string $type): MessagePayload
    {
        return DeliveryKind::fileIdPayload($type, (string)$payload['provider_file_id'], (string)($payload['caption'] ?? ''));
    }

    /**
     * Media for a channel that fetches it by URL: the link and what the connector needs to pick a message type.
     * `type` stays what the content type implies, as a hint; the connector chooses by `mime_type`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function toLinkPayload(array $payload, SendMessageContentType $contentType, PublicMediaLink $link): MessagePayload
    {
        $media = [
            'url'       => $link->url,
            'mime_type' => $link->mimeType,
            'size'      => $link->size,
            'file_name' => $link->fileName,
            'kind'      => $link->kind->value,
        ];

        $type = match ($contentType) {
            SendMessageContentType::Image => 'photo',
            SendMessageContentType::Video => 'video',
            SendMessageContentType::Voice => 'voice',
            default                       => 'document',
        };

        return new MessagePayload(
            type: $type,
            text: SendMessageContentType::Voice === $contentType ? '' : (string)($payload['caption'] ?? ''),
            media: $media,
        );
    }

    /**
     * The stored buttons of a node as a channel-neutral set, ordered by row, then by position in the row.
     * An inline keyboard becomes callback buttons whose payload is the session and button ids — or the button's own
     * `callback_payload` when the caller made one (an `ask_person` question's), and a button with a `web_app_url` (a
     * `form` node's) opens that web app instead; a reply keyboard
     * becomes reply buttons, except those marked `special`, which ask the user to share a contact or a location.
     * A node without buttons gives no set: the message goes out as plain text.
     *
     * @param  list<array<string, mixed>>  $buttons
     */
    private function buildButtons(array $buttons, KeyboardMode $keyboardMode, string $sessionId): ?ButtonSet
    {
        $rows = [];

        usort($buttons, static function (array $left, array $right): int {
            $leftRow  = (int)($left['row'] ?? 0);
            $rightRow = (int)($right['row'] ?? 0);

            if ($leftRow !== $rightRow) {
                return $leftRow <=> $rightRow;
            }

            return ((int)($left['order'] ?? 0)) <=> ((int)($right['order'] ?? 0));
        });

        foreach ($buttons as $button) {
            $rowIndex = (int)($button['row'] ?? 0);
            $rows[$rowIndex] ??= [];

            $label = (string)($button['label'] ?? '');

            $rows[$rowIndex][] = match ($keyboardMode) {
                KeyboardMode::Inline => is_string($button['web_app_url'] ?? null) && '' !== $button['web_app_url']
                    ? new Button($label, ButtonAction::OpenWebApp, url: $button['web_app_url'])
                    : new Button(
                        $label,
                        ButtonAction::Callback,
                        is_string($button['callback_payload'] ?? null) && '' !== $button['callback_payload']
                            ? $button['callback_payload']
                            : CallbackDataCodec::encode($sessionId, (string)($button['id'] ?? '')),
                    ),
                KeyboardMode::Reply => new Button($label, match ($button['special'] ?? null) {
                    'request_contact'  => ButtonAction::ShareContact,
                    'request_location' => ButtonAction::ShareLocation,
                    default            => ButtonAction::Reply,
                }),
            };
        }

        if ([] === $rows) {
            return null;
        }

        ksort($rows);

        return new ButtonSet(array_values($rows));
    }
}
