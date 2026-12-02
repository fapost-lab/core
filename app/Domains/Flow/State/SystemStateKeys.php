<?php

declare(strict_types=1);

namespace App\Domains\Flow\State;

use Fapost\Foundation\Flow\Enums\StateNamespace;

final class SystemStateKeys
{
    public const string STARTED_AT_LEAF   = 'started_at';
    public const string RETRY_COUNT_LEAF  = 'retry_count';
    public const string SENT_MESSAGES     = StateNamespace::System->value . '.sent_messages';
    public const string STARTED_AT        = StateNamespace::System->value . '.started_at';
    public const string RETRY_COUNT       = StateNamespace::System->value . '.retry_count';
    public const string DELAY_NODE_PREFIX = StateNamespace::System->value . '.delay';

    /**
     * Prefix for the per-node marker written when a handler returns
     * {@see \Fapost\Foundation\DTO\NodeExecutionResult::delayed()} with a
     * `resumeAt`. Full path: `system.delayed.{nodeId}.resume_at` (ISO-8601).
     * Written directly by {@see \App\Domains\Flow\Services\FlowSessionPersister}
     * — never through handler `stateChanges` — so the
     * {@see SystemStateNamespacePolicy} allowlist does not need to open up for
     * it. Cleared once that node returns a non-`Delayed` result.
     */
    public const string DELAYED_RESULT_PREFIX = StateNamespace::System->value . '.delayed';
    /**
     * Channel identity projected at session start — see
     * {@see ChannelStateProjector}. Read-only for flow
     * authors: `system.channel.bot_username`, `.bot_handle`, `.link`, `.type`.
     */
    public const string CHANNEL_LEAF                 = 'channel';
    public const string CHANNEL                      = StateNamespace::System->value . '.channel';
    public const string LANGUAGE                     = StateNamespace::System->value . '.language';
    public const string SEND_MESSAGE_TIMEOUT_PREFIX  = StateNamespace::System->value . '.send_message.timeout';
    public const string SEND_MESSAGE_RESPONSE_PREFIX = StateNamespace::System->value . '.send_message.response';
    public const string SEND_MESSAGE_DYNAMIC_BUTTONS = StateNamespace::System->value . '.send_message.dynamic_buttons';

    /**
     * Prefix for the per-node `notify_staff` dispatch marker. Full path:
     * `system.staff_notified.{nodeId}`. Set once the delivery job is queued so a
     * re-execution of the node never dispatches a duplicate notification.
     */
    public const string STAFF_NOTIFIED_PREFIX = StateNamespace::System->value . '.staff_notified';

    /**
     * Prefix for the per-node `notify` contacts-mode dispatch marker. Full path:
     * `system.contacts_notified.{nodeId}`. Set once the fan-out job is queued so a
     * re-execution of the node never enqueues a duplicate broadcast.
     */
    public const string CONTACTS_NOTIFIED_PREFIX = StateNamespace::System->value . '.contacts_notified';

    /**
     * Prefix for the per-node `set_tag` execution marker. Full path:
     * `system.set_tag.{nodeId}`. Set after the tag mutations are applied so a
     * re-execution of the node (queue retry under the session lock) never
     * re-applies non-idempotent actions such as `toggle`.
     */
    public const string SET_TAG_PREFIX = StateNamespace::System->value . '.set_tag';

    /**
     * Prefix for per-input-node retry counters. Full path:
     * `system.input.{nodeId}.retry_count`. Incremented whenever validation
     * fails; cleared when the node finally emits success or `invalid`.
     */
    public const string INPUT_RETRY_PREFIX = StateNamespace::System->value . '.input';

    /**
     * Prefix for the per-node `request_operator` marker. Full path: `system.request_operator.{nodeId}`, holding the id
     * of the operator request the node placed or bound to. A re-execution of the node while that request still waits
     * places nothing new; once the request has ended, the next pass (a loop) places a new one.
     */
    public const string REQUEST_OPERATOR_PREFIX = StateNamespace::System->value . '.request_operator';

    /**
     * Prefix for the per-node `ask_person` marker. Full path: `system.ask_person.{nodeId}.question_id`, holding the id
     * of the question the node asked and waits for. Cleared when the node leaves, so the next pass (a loop) asks anew.
     */
    public const string ASK_PERSON_PREFIX = StateNamespace::System->value . '.ask_person';

    /**
     * Prefix for the per-node `auth_request@2` marker. Full path: `system.auth.{nodeId}`, holding the challenge
     * in progress (`active`, `challenge`, `attempts`, and for a code method `sends` and `last_sent_at`) and never the
     * code. Only `auth_request` writes `system.*` here, so a flow cannot reset its attempts. When the node exits only
     * `challenge` stays, so entering it again starts the next challenge.
     */
    public const string AUTH_REQUEST_PREFIX = StateNamespace::System->value . '.auth';

    /**
     * Prefix for the per-node `form` marker. Full path: `system.form.{nodeId}`, holding the form the node sent and the
     * snapshot the link is bound to (`form_id`, `form_version`, `audience`, `expires_at`) and, once the submission path
     * resumes the session, the accepted `submission` (`id`, `answers`). Never the link token. Cleared when the node
     * leaves, so the next pass (a loop) sends the form anew.
     */
    public const string FORM_PREFIX = StateNamespace::System->value . '.form';
}
