<?php

declare(strict_types=1);

namespace App\Domains\Flow\Handlers;

/**
 * `form@1` — the `form` node as first published: sends the form, waits, saves the answers to `save_to`.
 *
 * It stores and validates `contact_mapping` but never applies it: a flow published before the mapping existed must not
 * start writing to its contacts. Applied by {@see FormV2NodeHandler} (`form@2`). The behaviour, the config and the
 * constants (`FormNodeHandler::TYPE`, `::SUBMITTED`, `::markerKey()`, ...) are those of {@see AbstractFormNodeHandler}.
 */
final class FormNodeHandler extends AbstractFormNodeHandler
{
    public function version(): int
    {
        return 1;
    }
}
