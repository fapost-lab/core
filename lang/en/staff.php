<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Staff',
    ],

    'notifications' => [
        'escalation_subject' => 'Notification from :app',
        'open'               => 'Open',
    ],

    'tenant_settings' => [
        'title'      => 'Settings',
        'navigation' => 'Settings',
        'subtitle'   => 'Tenant-wide configuration shared across all assistants.',
        'saved'      => 'Settings saved',
        'tabs'       => [
            'languages'     => 'Languages',
            'runtime'       => 'Runtime',
            'broadcasts'    => 'Broadcasts',
            'conversations' => 'Conversations',
        ],
        'sections' => [
            'messaging' => 'Messaging',
            'flow'      => 'Flow execution',
        ],
        'fields' => [
            'content_base_language'      => 'Content base language',
            'content_base_language_help' => 'Source language used to author flow content. Cannot be changed after the first flow is published.',
            'available_languages'        => 'Available languages',
            'available_languages_help'   => 'Languages available for translation in the flow content manager.',
            'fallback_language'          => 'Fallback language',
            'fallback_language_help'     => 'Used when neither contact nor assistant define a language.',
            'messaging_rate_limit'       => 'Messages per minute (per chat)',
            'broadcast_chunk_size'       => 'Broadcast chunk size',
            'broadcast_backpressure'     => 'Broadcast backpressure',
            'conversation_logging'       => 'Conversation log',
            'conversation_media_fetch'   => 'Download inbound media',
            'flow_session_ttl'           => 'Flow session TTL (seconds)',
            'max_retry_attempts'         => 'Max node retry attempts',
            'flow_fallback_message'      => 'Flow fallback message',
        ],
        'actions' => [
            'save' => 'Save',
        ],
        'errors' => [
            'fallback_not_in_available' => 'Fallback language must be one of the available languages.',
            'base_lang_locked'          => 'Content base language cannot be changed after publishing flows.',
        ],
    ],

    'permission_groups' => [
        'assistants'    => 'Assistants',
        'users'         => 'Users',
        'content'       => 'Content',
        'contacts'      => 'Contacts',
        'conversations' => 'Conversations',
        'analytics'     => 'Analytics',
        'system'        => 'System',
        'automations'   => 'Automations',
    ],

    'api_tokens' => [
        'expiring' => [
            'title'  => 'API token “:name” expires soon',
            'body'   => 'The API token “:name” (…:last_four) expires on :date. Rotate it before then and give the new token to the integrations that use it.',
            'action' => 'Open API tokens',
        ],
    ],

    'permissions' => [
        'labels' => [
            'manage_assistants'         => 'Manage assistants',
            'manage_channels'           => 'Manage channels',
            'rotate_channel_token'      => 'Rotate channel webhook hash',
            'manage_assistant_settings' => 'Edit assistant settings',
            'manage_flow'               => 'Manage flows (legacy)',
            'manage_flow_definitions'   => 'Create / edit flow drafts',
            'publish_flow'              => 'Publish flow to live',
            'view_flow_sessions'        => 'View flow sessions & logs',
            'manage_flow_groups'        => 'Manage groups',
            'manage_translations'       => 'Edit translations',
            'manage_broadcast'          => 'Manage broadcasts',
            'manage_rag'                => 'Manage RAG / knowledge',
            'view_media'                => 'View media library',
            'manage_media'              => 'Manage media library',
            'manage_forms'              => 'Manage forms',
            'manage_users'              => 'Manage users',
            'manage_roles'              => 'Manage roles',
            'view_contacts'             => 'View contacts',
            'manage_contacts'           => 'Manage contacts',
            'view_conversations'        => 'View conversations',
            'reply_conversations'       => 'Reply in conversations',
            'view_analytics'            => 'View analytics',
            'view_system'               => 'View system',
            'manage_settings'           => 'Manage settings',
            'view_operator_screens'     => 'View operator screens',
            'view_activity_log'         => 'View the activity log',
            'manage_api_tokens'         => 'Manage API tokens',
            'manage_automations'        => 'Manage automations',
            'manage_credentials'        => 'Manage credentials',
            'use_credentials'           => 'Use credentials',
            'view_run_payloads'         => 'View run payloads',
            'start_flow_runs'           => 'Start flow runs through the API',
            'rerun_flow'                => 'Re-run failed automation runs',
        ],
        'descriptions' => [
            'rotate_channel_token'  => 'Reissues the webhook URL hash. Existing webhook configurations become invalid until re-configured on the platform side.',
            'publish_flow'          => 'Promotes a draft to live. Takes effect immediately for all incoming sessions.',
            'manage_roles'          => 'Create and edit custom roles with their permission sets.',
            'manage_flow'           => 'Legacy coarse-grained permission. Covers all flow operations. Use granular permissions for new roles.',
            'view_conversations'    => 'Opens full message transcripts between contacts and the assistant, including media.',
            'reply_conversations'   => 'Sends messages to a contact from the operator inbox under the assistant identity.',
            'view_operator_screens' => 'Opens the queue dashboard and the other operator screens of the whole installation: job payloads, logs and load figures.',
            'view_activity_log'     => 'Opens the audit log of the workspace: who did what in the console and when, including platform support inside the workspace.',
            'manage_api_tokens'     => 'Opens the API tokens screen: issue, rotate and revoke the tokens outside systems use to reach this workspace. A token never gets this permission.',
            'manage_automations'    => 'Makes schedule, webhook, API and event triggers live, changes or removes them on publish, and turns on flows that have them.',
            'manage_credentials'    => 'Opens the credentials screen: lists, creates, replaces and deletes the secrets flows use to call outside systems.',
            'use_credentials'       => 'Picks a saved credential in a call node and tests a call with it. The value is never shown.',
            'view_run_payloads'     => 'Shows the full input and output of each node in a run\'s trace, including answers from outside services.',
            'start_flow_runs'       => 'Lets a token start runs of published flows through their API trigger. Only administrators can put it on a token, since it reaches the flows of every assistant.',
            'rerun_flow'            => 'Runs a failed automation run again from the start with the same trigger payload. Every request to outside systems and every message of the flow is sent again.',
            'manage_forms'          => 'Opens the forms of an assistant: creates, edits and deletes the forms its flows send to collect several answers on one screen.',
        ],
        'sensitive_warning' => 'Sensitive — review carefully before assigning.',
    ],

    'users' => [
        'label'        => 'User',
        'plural_label' => 'Users',

        'limit' => [
            'reached_title' => 'Staff limit reached',
            'hint'          => 'Limit reached (:current of :limit)',
        ],

        'fields' => [
            'name'     => 'Name',
            'email'    => 'Email',
            'phone'    => 'Phone',
            'role'     => 'Role',
            'roles'    => 'Roles',
            'password' => 'Password',
        ],

        'table' => [
            'name'   => 'Name',
            'email'  => 'Email',
            'phone'  => 'Phone',
            'status' => 'Status',
            'active' => 'Active',
            'roles'  => 'Roles',
        ],

        'status' => [
            'pending'   => 'Pending',
            'active'    => 'Active',
            'suspended' => 'Suspended',
        ],

        'platform_support' => 'Platform support',

        'actions' => [
            'resend_activation' => 'Resend activation',
            'deactivate'        => 'Deactivate',
            'activate'          => 'Activate',
        ],
    ],

    'support_access' => [
        'banner'         => 'You are signed in as platform support (:name, :email).',
        'leave'          => 'Sign out',
        'invalid_link'   => 'The support access link is invalid or has expired.',
        'reserved_email' => 'Addresses on the .invalid domain are reserved.',
        'protected'      => 'The platform support account cannot be changed.',
    ],

    'assistants' => [
        'label'        => 'Assistant',
        'plural_label' => 'Assistants',

        'limit' => [
            'reached_title' => 'Assistant limit reached',
            'hint'          => 'Limit reached (:current of :limit)',
        ],

        'fields' => [
            'name'                => 'Name',
            'default_language'    => 'Default language',
            'available_languages' => 'Available languages',
            'is_active'           => 'Active',
            'fallback_message'    => 'Fallback message',
            'default_flow'        => 'Default flow',
            'default_flow_help'   => 'Available after Flow domain is enabled.',
            'settings'            => 'Settings',
            'settings_key'        => 'Key',
            'settings_value'      => 'Value',
            'settings_add'        => 'Add entry',
        ],

        'table' => [
            'updated_at' => 'Updated',
        ],

        'actions' => [
            'manage' => 'Manage',
        ],
    ],

    'channels' => [
        'label'        => 'Channel',
        'plural_label' => 'Channels',

        'limit' => [
            'reached_title' => 'Channel limit reached',
            'hint'          => 'Limit reached (:current of :limit)',
        ],

        'fields' => [
            'type'                 => 'Channel',
            'token'                => 'Token',
            'secret_token'         => 'Secret token',
            'secret_token_help'    => 'Used for Telegram X-Telegram-Bot-Api-Secret-Token verification.',
            'is_active'            => 'Active',
            'webhook_hash'         => 'Webhook hash',
            'webhook_hash_help'    => 'Public part of the webhook URL registered with the provider. Change it with the "Rotate webhook hash" action.',
            'bot_link'             => 'Bot',
            'bot_link_pending'     => 'Awaiting registration',
            'allowed_updates'      => 'Allowed updates',
            'allowed_updates_help' => 'Telegram update types that this webhook should receive.',
            'max_connections'      => 'Max connections',
            'max_connections_help' => 'Telegram webhook delivery parallelism, from 1 to 100. Defaults to 40.',
            'config'               => 'Channel settings',
            'config_key'           => 'Key',
            'config_value'         => 'Value',
            'config_add'           => 'Add setting',
            'webhook_status'       => 'Webhook',
            'webhook_failed'       => 'Not registered',
            'updated_at'           => 'Updated',
        ],

        'types' => [
            'telegram' => 'Telegram',
        ],

        'actions' => [
            'rotate_webhook_hash'             => 'Rotate webhook hash',
            'rotate_webhook_hash_description' => 'The public webhook URL will change. Update the channel webhook configuration after rotation.',
            'reregister_webhook'              => 'Register webhook again',
            'generate_secret_token'           => 'Generate',
            'select_all'                      => 'Select all',
            'clear_all'                       => 'Clear',
        ],

        'notifications' => [
            'hash_rotated_title'              => 'Webhook hash rotated',
            'webhook_failed_title'            => 'Webhook not registered',
            'webhook_failed_body'             => 'The channel is saved, but the provider did not accept the webhook, so it receives no messages yet. Check the token and use "Register webhook again".',
            'webhook_deregister_failed_title' => 'Webhook removal not confirmed',
            'webhook_deregister_failed_body'  => 'The change is saved, but the provider did not confirm removing the old webhook. It is harmless: nothing is routed to it any more.',
            'webhook_registered_title'        => 'Webhook registered',
        ],
    ],

    'tenant_translations' => [
        'label'        => 'Translation',
        'plural_label' => 'Translations',
        'navigation'   => 'Translations',
        'subtitle'     => 'System messages and labels the bot sends to end users. Catalog defaults are pre-filled — fill any cell to override per language.',
        'saved'        => 'Translations saved',
        'reset_done'   => 'Overrides removed for this key',

        'fields' => [
            'key'                 => 'Key',
            'group'               => 'Group',
            'description'         => 'Description',
            'locale_default_hint' => 'System default: ":default"',
        ],

        'actions' => [
            'edit'  => 'Edit',
            'save'  => 'Save',
            'reset' => 'Reset to defaults',
        ],
    ],

    'roles' => [
        'label'        => 'Role',
        'plural_label' => 'Roles',

        'system' => [
            'admin'           => 'Administrator',
            'content_manager' => 'Content manager',
            'analyst'         => 'Analyst',
        ],

        'fields' => [
            'name'         => 'Name',
            'display_name' => 'Display name',
        ],

        'table' => [
            'name'         => 'Name',
            'display_name' => 'Display name',
            'system'       => 'System',
            'permissions'  => 'Permissions',
        ],
    ],

    'dashboard' => [
        'chart' => [
            'flow_activity' => [
                'heading'  => 'Flow Activity (last 14 days)',
                'executed' => 'Executed',
                'failed'   => 'Failed',
            ],
        ],
        'stats' => [
            'assistants' => [
                'label'       => 'Assistants',
                'description' => ':count active',
            ],
            'contacts' => [
                'label'       => 'Contacts',
                'description' => 'Total registered',
            ],
            'channels' => [
                'label'       => 'Channels',
                'description' => ':total total, :active connected',
            ],
            'published_flows' => [
                'label'       => 'Published flows',
                'description' => 'Deployed to production',
            ],
            'waiting_sessions' => [
                'label'       => 'Waiting sessions',
                'description' => 'Paused or awaiting user input',
            ],
            'staff_users' => [
                'label'       => 'Staff users',
                'description' => 'With access to this tenant',
            ],
        ],
    ],

    'workspace_export' => [
        'greeting' => 'Hello :name',
        'ready'    => [
            'subject'         => 'Your export of the workspace :workspace is ready',
            'body'            => 'The export of the data of the workspace ":workspace" you asked for is ready to download.',
            'available_until' => 'It is available until :expires_at. After that the file is deleted.',
            'who_may'         => 'Only administrators of the workspace, signed in, can download it: the button below opens the export page, not the file.',
            'button'          => 'Open the export page',
        ],
        'failed' => [
            'subject'   => 'The export of the workspace :workspace could not be built',
            'body'      => 'The export of the data of the workspace ":workspace" you asked for could not be built.',
            'too_large' => 'The workspace is too large for one export. Ask your operator to raise the limit or to export it for you.',
            'try_again' => 'Something went wrong while building the archive. You can try again from the export page.',
            'button'    => 'Open the export page',
        ],
    ],

    'workspace_deletion' => [
        'greeting'  => 'Hello :name',
        'scheduled' => [
            'subject'       => 'Deletion of the workspace :workspace is scheduled',
            'body'          => 'Deletion of the workspace ":workspace" was requested by :requested_by on :requested_at.',
            'starts'        => 'Deletion starts on :starts_at.',
            'irreversible'  => 'Everything in the workspace is deleted irreversibly: conversations, contacts, bots and channels, media files, users and settings. Nothing is kept and nothing can be restored.',
            'cancel_hint'   => 'Until then the workspace works as usual, and any administrator can cancel the deletion in the workspace settings.',
            'cancel_button' => 'Open the settings to cancel',
            'export_hint'   => 'Before then you can export the workspace\'s data: the file is available for a week and only administrators can download it.',
            'export_button' => 'Export data first',
        ],
        'cancelled' => [
            'subject'      => 'Deletion of the workspace :workspace is cancelled',
            'body'         => 'The deletion of the workspace ":workspace" was cancelled by :cancelled_by.',
            'requested'    => 'It had been requested by :requested_by on :requested_at.',
            'nothing_lost' => 'Nothing was deleted and the workspace goes on as before.',
        ],
    ],

    'password_reset' => [
        'subject'  => 'Reset your :app password',
        'greeting' => 'Hello :name',
        'body'     => 'We received a request to reset the password of your account. Use the button below to choose a new one.',
        'button'   => 'Choose a new password',
        'expires'  => 'The link works once and expires in :minutes minutes.',
        'ignore'   => 'If you did not ask for this, ignore this email: your password stays the same.',
    ],
];
