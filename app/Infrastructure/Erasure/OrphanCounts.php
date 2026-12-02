<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

/**
 * What an orphan sweep would erase in one tenant, as the dry run counts it: numbers only, no id and no text.
 * `messagesWithMedia` stands for the media files, which are not counted exactly (that needs every row's JSON read).
 */
final readonly class OrphanCounts
{
    public function __construct(
        public int $threads,
        public int $messages,
        public int $messagesWithMedia,
        public int $notifications,
        public int $sessionsWithContact,
        public int $sessionsOfDeletedFlows,
        public int $runsOfDeletedContacts,
        public int $descendants,
        public int $history,
        public int $logs,
        public int $ambiguousKept,
        public int $notFinishedSkipped,
        public int $flowsOfDeletedAssistants,
        public int $activeTriggersOfDeletedAssistants,
        public int $groupsOfDeletedAssistants,
        public int $ambiguousTriggersKept,
        public float $seconds,
    ) {
    }

    /**
     * @return array<string, int|float>
     */
    public function toArray(): array
    {
        return [
            'threads'                               => $this->threads,
            'messages'                              => $this->messages,
            'messages_with_media'                   => $this->messagesWithMedia,
            'notifications'                         => $this->notifications,
            'sessions_with_contact'                 => $this->sessionsWithContact,
            'sessions_of_deleted_flows'             => $this->sessionsOfDeletedFlows,
            'runs_of_deleted_contacts'              => $this->runsOfDeletedContacts,
            'descendants'                           => $this->descendants,
            'history'                               => $this->history,
            'logs'                                  => $this->logs,
            'ambiguous_kept'                        => $this->ambiguousKept,
            'not_finished_skipped'                  => $this->notFinishedSkipped,
            'flows_of_deleted_assistants'           => $this->flowsOfDeletedAssistants,
            'active_triggers_of_deleted_assistants' => $this->activeTriggersOfDeletedAssistants,
            'groups_of_deleted_assistants'          => $this->groupsOfDeletedAssistants,
            'ambiguous_triggers_kept'               => $this->ambiguousTriggersKept,
            'seconds'                               => $this->seconds,
        ];
    }
}
