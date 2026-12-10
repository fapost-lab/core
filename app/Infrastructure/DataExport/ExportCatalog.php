<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

use App\Domains\Conversation\Contracts\ConversationExportReaderInterface;
use App\Domains\Flow\Contracts\FlowLogExportReaderInterface;
use App\Infrastructure\DataExport\Sections\ExportSectionInterface;
use App\Infrastructure\DataExport\Sections\ReaderSection;
use App\Infrastructure\DataExport\Sections\TableSection;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * The one place that decides what goes into a workspace's export. Every exported table lists its columns by name, so a
 * column added later is not exported until someone adds it here; every table that is not exported is named below with
 * the reason. `ExportCatalogCoverageTest` reads the migrated schema and fails for a table or column that is in neither
 * list, and `ExportSecretsTest` builds an archive over seeded secrets and looks for them in its bytes.
 *
 * `tenant_id` is left out of every table: the workspace is the whole archive, and the manifest names it. A column that
 * holds a secret (a token, a hash, a password, a channel's config) is never exported. The platform support user is not
 * exported: it belongs to the platform operator, not to the workspace.
 */
final readonly class ExportCatalog
{
    /** The reason `tenant_id` is left out of every table. */
    public const string TENANT_ID_REASON = 'Implied: the archive is one workspace, named in the manifest.';

    public function __construct(
        private ConnectionResolverInterface $database,
        private ConversationExportReaderInterface $conversations,
        private FlowLogExportReaderInterface $flowLogs,
    ) {
    }

    /**
     * @return list<ExportSectionInterface>
     */
    public function sections(): array
    {
        $db = $this->database;

        $table = static fn (string $table, array $columns, array $keys, array $excluded = [], array $json = [], ?Closure $filter = null): TableSection => new TableSection(
            $db,
            $table,
            $table,
            $columns,
            $keys,
            self::withTenantId($excluded),
            $json,
            $filter,
        );

        $notSupportUser = static fn (string $column): Closure => static function (Builder $query) use ($column): void {
            $query->whereNotIn($column, static fn (Builder $users) => $users->select('id')->from('users')->where('is_platform_support', true));
        };

        $liveMedia = static fn (string $column): Closure => static function (Builder $query) use ($column): void {
            $query->whereIn($column, static fn (Builder $files) => $files->select('id')->from('media_files')->whereNull('deleted_at'));
        };

        return [
            // People.
            $table('contacts', ['id', 'platform', 'external_id', 'language', 'is_authenticated', 'meta', 'attributes', 'created_at', 'updated_at'], ['id'], json: ['meta', 'attributes']),
            $table('channel_contacts', ['id', 'contact_id', 'channel_id', 'last_interaction_at', 'created_at', 'updated_at'], ['id']),
            $table('contact_groups', ['id', 'name', 'description', 'created_at', 'updated_at'], ['id']),
            $table('contact_group_members', ['contact_group_id', 'contact_id'], ['contact_group_id', 'contact_id']),
            $table('contact_tags', ['id', 'contact_id', 'tag', 'tagged_by', 'tagged_at'], ['id']),
            $table('contact_segments', ['id', 'name', 'rules', 'cached_count', 'cached_count_at', 'created_at', 'updated_at'], ['id'], json: ['rules']),

            // Channels: never the bot token, the webhook secret, the public webhook hash or the config.
            $table(
                'channels',
                ['id', 'assistant_id', 'type', 'is_active', 'webhook_status', 'webhook_status_at', 'created_at', 'updated_at'],
                ['id'],
                excluded: [
                    'token'               => 'Secret: the channel\'s bot or API token.',
                    'secret_token'        => 'Secret: the channel\'s webhook secret.',
                    'webhook_public_hash' => 'Secret: the hash in the channel\'s public webhook address.',
                    'config'              => 'May hold provider credentials.',
                ],
            ),

            // Conversations: the thread rows here, the messages through the Conversation domain's port.
            $table(
                'conversations',
                ['id', 'assistant_id', 'contact_id', 'channel_id', 'platform', 'status', 'owner_type', 'owner_staff_user_id', 'last_message_at', 'last_inbound_at', 'last_outbound_at', 'last_message_preview', 'unread_count', 'message_count', 'meta', 'created_at', 'updated_at', 'queued_at', 'operator_request_id', 'operator_request'],
                ['id'],
                json: ['meta', 'operator_request'],
            ),
            new ReaderSection(
                'conversation_messages',
                'conversation_messages',
                ['id', 'conversation_id', 'contact_id', 'assistant_id', 'channel_id', 'direction', 'sender_type', 'sender_staff_user_id', 'content_type', 'text', 'payload', 'media', 'provider_message_id', 'reply_to_provider_message_id', 'status', 'error', 'origin', 'origin_ref', 'created_at'],
                ['tenant_id' => self::TENANT_ID_REASON, 'idempotency_key' => 'Internal key that keeps a delivery from being recorded twice.'],
                ['payload', 'media', 'error', 'origin_ref'],
                fn (array $columns, ?string $after, int $limit): array => $this->conversations->messagesAfter($columns, $after, $limit),
            ),

            // Assistants and content.
            $table('assistants', ['id', 'name', 'is_active', 'default_flow_id', 'settings', 'default_language', 'commands', 'fallback_message', 'busy_message', 'available_countries', 'created_at', 'updated_at'], ['id'], json: ['settings', 'commands', 'available_countries']),
            $table('assistant_translations', ['id', 'assistant_id', 'key', 'language', 'value', 'created_at', 'updated_at'], ['id']),
            $table('content_groups', ['id', 'assistant_id', 'name', 'created_at', 'updated_at'], ['id']),

            // Flows.
            $table('flow_definitions', ['id', 'flow_id', 'version', 'name', 'nodes', 'edges', 'is_active', 'created_at', 'updated_at', 'published_at', 'expression_engine', 'logging_enabled', 'is_public', 'kind', 'republished_by_template_flow_id', 'republished_by_template_version', 'triggers'], ['id'], json: ['nodes', 'edges', 'triggers']),
            $table('flow_drafts', ['id', 'flow_id', 'assistant_id', 'draft_version', 'name', 'description', 'is_public', 'is_active', 'nodes', 'created_at', 'updated_at', 'content_group_id', 'edges', 'logging_enabled', 'kind', 'expression_engine', 'triggers'], ['id'], json: ['nodes', 'edges', 'triggers']),
            $table('flow_triggers', ['id', 'assistant_id', 'flow_id', 'type', 'is_active', 'priority', 'config', 'last_run_at', 'next_run_at', 'created_at', 'updated_at'], ['id'], json: ['config']),
            $table('flow_template_usages', ['host_flow_id', 'host_definition_id', 'template_flow_id'], ['host_flow_id', 'host_definition_id', 'template_flow_id']),
            $table('flow_sessions', ['id', 'assistant_id', 'contact_id', 'flow_definition_id', 'flow_version', 'current_node_id', 'state', 'status', 'version', 'expires_at', 'created_at', 'updated_at', 'parent_session_id', 'parent_resume_node_id', 'end_status', 'run_kind', 'trigger_id', 'fire_key', 'step_count', 'segment_id', 'loop_step_count', 'deadline_at', 'failure_reason', 'loop_iteration_step_count', 'event_chain_depth', 'start_key', 'trigger_payload'], ['id'], json: ['state', 'trigger_payload']),
            $table('flow_session_history', ['id', 'session_id', 'node_id', 'event_type', 'path', 'old_value', 'new_value', 'metadata', 'created_at'], ['id'], json: ['old_value', 'new_value', 'metadata']),
            $table(
                'flow_questions',
                ['id', 'session_id', 'node_id', 'execution_key', 'contact_id', 'assistant_id', 'buttons', 'status', 'answer_button_id', 'answered_at', 'expires_at', 'external_message_id', 'late_answer_text', 'created_at', 'updated_at'],
                ['id'],
                excluded: ['token' => 'Secret: the one-time token of the question\'s link.'],
                json: ['buttons'],
            ),
            new ReaderSection(
                'flow_logs',
                'flow_logs',
                ['id', 'session_id', 'node_id', 'node_type', 'node_version', 'status', 'source_handle', 'state_changes', 'resolved', 'error', 'created_at'],
                [],
                ['state_changes', 'resolved', 'error'],
                fn (array $columns, ?string $after, int $limit): array => $this->flowLogs->logsAfter($columns, $after, $limit),
            ),
            $table(
                'flow_webhook_endpoints',
                ['id', 'flow_id', 'trigger_id', 'secret_rotated_at', 'created_at', 'updated_at'],
                ['id'],
                excluded: [
                    'token'  => 'Secret: the token in the endpoint\'s address.',
                    'secret' => 'Secret: the endpoint\'s signing secret.',
                ],
            ),

            // Forms.
            $table('forms', ['id', 'assistant_id', 'content_group_id', 'name', 'schema', 'version', 'created_at', 'updated_at'], ['id'], json: ['schema']),
            $table('form_versions', ['id', 'form_id', 'version', 'schema', 'created_at'], ['id'], json: ['schema']),
            $table('form_submissions', ['id', 'submission_id', 'form_id', 'form_version', 'contact_id', 'answers', 'submitted_at'], ['id'], json: ['answers']),
            $table('form_uploads', ['id', 'token_id', 'form_id', 'contact_id', 'field_id', 'media_file_id', 'size', 'claimed_at', 'expires_at', 'created_at'], ['id']),

            // Broadcasts.
            $table('broadcasts', ['id', 'assistant_id', 'name', 'target_type', 'target_tags', 'status', 'total_recipients', 'sent_count', 'failed_count', 'skipped_count', 'created_by', 'started_at', 'completed_at', 'created_at', 'updated_at', 'target_segment_id', 'message', 'stop_reason', 'origin', 'flow_id', 'flow_session_id', 'flow_node_id', 'origin_key', 'chain_depth'], ['id'], json: ['target_tags', 'message']),
            $table('broadcast_recipients', ['id', 'broadcast_id', 'contact_id', 'channel_id', 'status', 'provider_message_id', 'error', 'sent_at', 'created_at', 'updated_at'], ['id']),

            // Staff.
            $table(
                'users',
                ['id', 'name', 'email', 'email_verified_at', 'phone', 'status', 'is_active', 'locale', 'created_at', 'updated_at'],
                ['id'],
                excluded: [
                    'password'                    => 'Secret: the password hash.',
                    'remember_token'              => 'Secret: the sign-in cookie\'s token.',
                    'is_platform_support'         => 'Only users that are not the platform support user are exported.',
                    'pinned_applications'         => 'Console layout preference.',
                    'onboarding_checklist_hidden' => 'Console layout preference.',
                    'builder_mode'                => 'Console layout preference.',
                ],
                filter: static fn (Builder $query) => $query->where('is_platform_support', false),
            ),
            $table('roles', ['id', 'name', 'guard_name', 'display_name', 'is_system', 'priority', 'created_at', 'updated_at'], ['id']),
            $table('permissions', ['id', 'name', 'guard_name', 'created_at', 'updated_at'], ['id']),
            $table('model_has_roles', ['role_id', 'model_type', 'model_id'], ['role_id', 'model_type', 'model_id'], filter: $notSupportUser('model_id')),
            $table('role_has_permissions', ['permission_id', 'role_id'], ['permission_id', 'role_id']),
            $table('model_has_permissions', ['permission_id', 'model_type', 'model_id'], ['permission_id', 'model_type', 'model_id'], filter: $notSupportUser('model_id')),
            $table('user_assistants', ['user_id', 'assistant_id'], ['user_id', 'assistant_id'], filter: $notSupportUser('user_id')),

            // Workspace configuration.
            $table('tenant_variable_schema', ['id', 'storage', 'group', 'name', 'type', 'declared_in_flow_id', 'declared_by_node_id', 'updated_at', 'properties'], ['id'], json: ['properties']),
            $table('tenant_translations', ['id', 'key', 'language', 'value', 'created_at', 'updated_at'], ['id']),
            $table('tenant_events', ['id', 'event_name', 'created_at', 'updated_at'], ['id']),
            $table(
                'settings',
                ['id', 'group', 'name', 'locked', 'payload', 'created_at', 'updated_at'],
                ['id'],
                json: ['payload'],
                filter: static fn (Builder $query) => $query->where('group', 'tenant'),
            ),

            // Media: the rows here, the files in `media/`. A file in the trash is not exported.
            $table('media_folders', ['id', 'parent_id', 'name', 'path_cache', 'created_by', 'created_at', 'updated_at'], ['id']),
            $table(
                'media_files',
                ['id', 'blob_id', 'folder_id', 'name', 'kind', 'metadata', 'uploaded_by', 'source', 'created_at', 'updated_at'],
                ['id'],
                excluded: ['deleted_at' => 'Only files that are not in the trash are exported.'],
                json: ['metadata'],
                filter: static fn (Builder $query) => $query->whereNull('deleted_at'),
            ),
            $table(
                'media_blobs',
                ['id', 'content_hash', 'storage_disk', 'size', 'mime_type', 'created_at', 'updated_at'],
                ['id'],
                excluded: ['storage_path' => 'Internal location in the storage; the media folder names each file.'],
                filter: static fn (Builder $query) => $query->whereIn('id', static fn (Builder $files) => $files->select('blob_id')->from('media_files')->whereNull('deleted_at')),
            ),
            $table('media_file_references', ['id', 'media_file_id', 'reference_type', 'reference_id', 'snapshot', 'created_at'], ['id'], json: ['snapshot'], filter: $liveMedia('media_file_id')),

            // The record of what happened.
            $table('activity_log', ['id', 'log_name', 'description', 'event', 'subject_type', 'subject_id', 'causer_type', 'causer_id', 'actor_kind', 'actor_label', 'subject_label', 'assistant_id', 'attribute_changes', 'properties', 'created_at'], ['id'], json: ['attribute_changes', 'properties']),
            $table('analytics_events', ['id', 'event_type', 'payload', 'occurred_at'], ['id'], json: ['payload']),
            $table('notifications', ['id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at'], ['id'], json: ['data']),
        ];
    }

    /**
     * The tables that are never exported, each with the reason. Solution tables are outside the catalogue by design
     * (see {@see self::notIncluded()}).
     *
     * @return array<string, string>
     */
    public function excludedTables(): array
    {
        return [
            'credentials'                => 'Secrets: saved credentials a flow\'s call node uses.',
            'credential_oauth_grants'    => 'Secrets: access and refresh tokens.',
            'api_tokens'                 => 'Secrets: the hashes of the workspace\'s API tokens.',
            'sessions'                   => 'Sign-in sessions.',
            'password_reset_tokens'      => 'Secrets: password reset tokens.',
            'user_activation_tokens'     => 'Secrets: activation tokens.',
            'support_access_entries'     => 'The platform operator\'s own sign-in record.',
            'data_erasures'              => 'The platform\'s own record of erasing deleted data.',
            'data_erasure_targets'       => 'The platform\'s own record of erasing deleted data.',
            'workspace_exports'          => 'The platform\'s own record of exports.',
            'limit_refusals'             => 'The platform\'s own accounting of refused work, not the workspace\'s data.',
            'flow_callgraph_edges'       => 'Derived from the flows and rebuilt from them.',
            'flow_trigger_states'        => 'Runtime state of the triggers.',
            'persistent_inline_buttons'  => 'Message identifiers at the messaging provider.',
            'media_channel_refs'         => 'File identifiers at the messaging providers.',
            'form_link_token_uses'       => 'One-time marks of form links.',
            'solution_activations'       => 'Outside this export: Solutions need their own contract.',
            'solution_activation_events' => 'Outside this export: Solutions need their own contract.',
            'solution_migrations'        => 'Outside this export: Solutions need their own contract.',
            'solution_schemas'           => 'Outside this export: Solutions need their own contract.',
            'migrations'                 => 'Schema bookkeeping.',
        ];
    }

    /**
     * What the manifest lists as left out, as `{entity, reason}` rows: the excluded tables, and the parts of exported
     * tables that were filtered on purpose.
     *
     * @return list<array{entity: string, reason: string}>
     */
    public function excludedEntries(): array
    {
        $entries = [];

        foreach ($this->excludedTables() as $table => $reason) {
            $entries[] = ['entity' => $table, 'reason' => $reason];
        }

        $entries[] = ['entity' => 'media_files (in the trash)', 'reason' => 'A file the workspace already moved to the trash is not exported.'];
        $entries[] = ['entity' => 'settings (other groups)', 'reason' => 'Only the workspace\'s own settings are exported; the rest is internal.'];
        $entries[] = ['entity' => 'users (platform support)', 'reason' => 'The platform support user belongs to the platform operator.'];

        return $entries;
    }

    /**
     * What is outside every export, named in the manifest.
     *
     * @return list<string>
     */
    public function notIncluded(): array
    {
        return ['solution tables'];
    }

    /**
     * @param  array<string, string>  $excluded
     *
     * @return array<string, string>
     */
    private static function withTenantId(array $excluded): array
    {
        // Every tenant table that has the column leaves it out; a table without it simply never lists it.
        return [...$excluded, 'tenant_id' => self::TENANT_ID_REASON];
    }
}
