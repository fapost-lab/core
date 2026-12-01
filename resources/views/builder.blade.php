<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Builder — FaPost</title>
    @include('partials.theme-script')
    {{-- The form editor is built from the kit and takes its stylesheet; the flow builder keeps its own. Never both: the
         kit's Tailwind base would restyle the flow builder, and builder.css would reshape the kit. --}}
    @if (str_starts_with($page['component'] ?? '', 'FormBuilder/'))
        @vite(['resources/css/ui.css', 'resources/js/builder/app.ts'])
    @else
        @vite(['resources/css/builder.css', 'resources/js/builder/app.ts'])
    @endif
    @inertiaHead
</head>
<body>
@inertia
</body>
</html>
