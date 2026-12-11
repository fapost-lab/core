<x-mail::message>
# {{ __('staff.password_reset.greeting', ['name' => $recipientName]) }}

{{ __('staff.password_reset.body') }}

<x-mail::button :url="$resetUrl">
{{ __('staff.password_reset.button') }}
</x-mail::button>

{{ __('staff.password_reset.expires', ['minutes' => $minutes]) }}

{{ __('staff.password_reset.ignore') }}
</x-mail::message>
