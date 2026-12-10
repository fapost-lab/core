<x-mail::message>
# {{ __('staff.workspace_export.greeting', ['name' => $recipientName]) }}

{{ __('staff.workspace_export.ready.body', ['workspace' => $workspace]) }}

**{{ __('staff.workspace_export.ready.available_until', ['expires_at' => $expiresAtLabel]) }}**

{{ __('staff.workspace_export.ready.who_may') }}

<x-mail::button :url="$pageUrl">
{{ __('staff.workspace_export.ready.button') }}
</x-mail::button>

</x-mail::message>
