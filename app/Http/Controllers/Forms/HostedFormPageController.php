<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forms;

use App\Domains\Flow\DTOs\HostedFormPageData;
use App\Domains\Flow\Services\HostedFormPage;
use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitFormRequest;
use Illuminate\Http\Response;

/**
 * `GET f/{token}` — the hosted form page, which a contact opens from the link a `form` node sent outside Telegram.
 *
 * It opens the link and renders the form or the page that says why there is none ({@see HostedFormPage}); the page
 * submits through `POST f/submit`. The token is in the URL; {@see \App\Http\Middleware\MarkHostedFormPageResponse} keeps every answer of it
 * out of caches and indexes and the browser's referrer. Opening writes nothing, so a messenger's link preview does no harm.
 */
final class HostedFormPageController extends Controller
{
    public function __invoke(string $token, HostedFormPage $page): Response
    {
        $data = mb_strlen($token) > SubmitFormRequest::MAX_TOKEN_LENGTH
            ? $page->notFound()
            : $page->open($token);

        return self::render($data, $token);
    }

    /**
     * The one place the page's view and its variables are given: the controller's pages and the throttled page of
     * {@see \App\Http\Middleware\MarkHostedFormPageResponse} are drawn the same way.
     */
    public static function render(HostedFormPageData $data, ?string $token = null): Response
    {
        return response()->view('forms.hosted', [
            'data'    => $data,
            'payload' => $data->isForm() && null !== $token ? [
                'token'     => $token,
                'language'  => $data->language,
                'fields'    => $data->fields,
                'accept'    => (object) $data->accept,
                'texts'     => $data->texts,
                'submitUrl' => route('forms.hosted.submit', absolute: false),
                'uploadUrl' => route('forms.hosted.upload', absolute: false),
            ] : null,
        ], $data->status);
    }
}
