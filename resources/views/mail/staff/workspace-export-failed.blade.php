<x-mail::message>
# {{ __('staff.workspace_export.greeting', ['name' => $recipientName]) }}

{{ __('staff.workspace_export.failed.body', ['workspace' => $workspace]) }}

@if ($tooLarge)
{{ __('staff.workspace_export.failed.too_large') }}
@else
{{ __('staff.workspace_export.failed.try_again') }}
@endif

<x-mail::button :url="$pageUrl">
{{ __('staff.workspace_export.failed.button') }}
</x-mail::button>

</x-mail::message>
