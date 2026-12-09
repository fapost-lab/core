{{--
    The hosted form page: the form a contact opened from a link outside Telegram, or the page that says why the link
    shows none. A form is drawn by resources/js/forms/hosted.ts from the JSON below; a refusal is plain HTML and needs
    no script. The contact's tenant is not branded here, and nothing is loaded from another host.
--}}
<!DOCTYPE html>
<html lang="{{ $data->language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $data->texts['title'] }}</title>

    @if ($data->isForm())
        @vite(['resources/css/ui.css', 'resources/js/forms/hosted.ts'])
    @else
        @vite(['resources/css/ui.css'])
    @endif
</head>
<body class="min-h-screen bg-background font-sans text-foreground antialiased">
    <main class="mx-auto flex min-h-screen w-full max-w-md flex-col justify-center px-4 py-8">
        @if ($data->isForm())
            <div id="hosted-form"></div>
            <script type="application/json" id="hosted-form-data">@json($payload)</script>
        @else
            <section class="rounded-xl border border-border bg-card p-6 text-center text-card-foreground shadow-sm sm:p-8">
                <h1 class="text-xl font-semibold">{{ $data->heading }}</h1>
                <p class="mt-2 text-sm text-muted-foreground">{{ $data->body }}</p>
            </section>
        @endif
    </main>
</body>
</html>
