<?php

declare(strict_types=1);

return [
    'label'        => 'Conversation',
    'plural_label' => 'Conversations',

    'fields' => [
        'contact'       => 'Contact',
        'platform'      => 'Channel',
        'last_message'  => 'Last message',
        'unread'        => 'Unread',
        'messages'      => 'Messages',
        'status'        => 'Status',
        'last_activity' => 'Last activity',
    ],

    'statuses' => [
        'open'    => 'Open',
        'closed'  => 'Closed',
        'snoozed' => 'Snoozed',
    ],

    'content_types' => [
        'text'     => 'Text',
        'photo'    => 'Photo',
        'document' => 'Document',
        'video'    => 'Video',
        'voice'    => 'Voice message',
        'audio'    => 'Audio',
        'location' => 'Location',
        'contact'  => 'Contact card',
        'callback' => 'Button press',
        'form'     => 'Form submitted',
        'unknown'  => 'Attachment',
    ],

    'form' => [
        'yes'   => 'Yes',
        'no'    => 'No',
        'empty' => '—',
    ],

    'delivery' => [
        'received'  => 'Received',
        'queued'    => 'Queued',
        'sent'      => 'Sent',
        'delivered' => 'Delivered',
        'read'      => 'Read',
        'failed'    => 'Failed',
    ],

    'message_count' => '{0} No messages|{1} :count message|[2,*] :count messages',
    'today'         => 'Today',
    'attachment'    => 'Attachment',
    'empty'         => 'No messages in this conversation yet.',
    'load_older'    => 'Load older messages',

    'authors' => [
        'bot'    => 'Assistant',
        'staff'  => 'Operator',
        'system' => 'System',
    ],

    'owner' => [
        'bot'         => 'Assistant is answering',
        'staff'       => 'Operator is answering',
        'staff_named' => ':name is answering',
    ],

    'actions' => [
        'close'         => 'Close',
        'reopen'        => 'Reopen',
        'reply'         => 'Reply',
        'take_over'     => 'Take over',
        'return_to_bot' => 'Return to assistant',
    ],

    'reply' => [
        'label'                => 'Message',
        'placeholder'          => 'Type a reply to the contact…',
        'hint'                 => 'Ctrl / ⌘ + Enter to send. The contact receives it on their channel.',
        'locked'               => 'The assistant is answering this thread. Take it over to reply yourself.',
        'required'             => 'Write something before sending.',
        'attach'               => 'Attach file',
        'attachment_remove'    => 'Remove attachment',
        'attachment_uploading' => 'Uploading…',
        'attachment_too_large' => 'The file is too large.',
    ],

    'notifications' => [
        'already_handled_by'      => 'Already handled by :name.',
        'not_holder'              => 'You no longer hold this conversation.',
        'reply_held_by_another'   => 'Another operator is handling this conversation.',
        'transferred'             => 'Conversation transferred to :name.',
        'transfer_ineligible'     => 'This user cannot take the conversation.',
        'seized'                  => 'You took the conversation over.',
        'reply_requires_takeover' => 'Take the conversation over before replying.',
        'reply_sent'              => 'Reply sent.',
        'reply_failed'            => 'Could not send the reply. Please try again.',
        'reply_undeliverable'     => 'This contact has no active channel to reply on.',
        'reply_limit_reached'     => 'The reply was not sent: the outbound message limit for this period is reached.',
        'taken_over'              => 'You are now handling this conversation.',
        'returned_to_bot'         => 'Conversation returned to the assistant.',
        'reply_duplicate'         => 'This reply was already sent.',
        'already_taken_over'      => 'Another operator is already handling this conversation.',
        'reply_unconfirmed'       => 'Sending this reply is not confirmed yet. Check the conversation before sending it again.',
    ],

    'media' => [
        'pending'               => 'Downloading…',
        'failed'                => 'Failed to download',
        'storage_limit_reached' => 'Not saved: media storage is full',
    ],

    'operator_notifications' => [
        'open'    => 'Open conversation',
        'message' => [
            'title' => 'New message from :contact',
            'body'  => 'In a conversation you are handling.',
        ],
        'transferred' => [
            'title' => ':actor handed you the conversation with :contact',
            'body'  => 'You are handling it now.',
        ],
        'seized' => [
            'title' => ':actor took over your conversation with :contact',
            'body'  => 'An administrator is handling it now.',
        ],
        'requested' => [
            'title'    => ':contact is waiting for an operator',
            'body'     => 'Accept the conversation to answer them.',
            'outcomes' => [
                'accepted'  => 'Accepted by :actor.',
                'cancelled' => 'The contact cancelled the request.',
                'timeout'   => 'Nobody accepted the request in time.',
            ],
        ],
    ],

    'navigation' => [
        'waiting' => ':count conversation waits for an operator|:count conversations wait for an operator',
    ],
];
