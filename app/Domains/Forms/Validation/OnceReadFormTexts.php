<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use App\Domains\Forms\Contracts\FormTextsInterface;

/**
 * A contact's texts for one check of answers, each validation message read once: every field asks for the messages of
 * its rules, so a form of many fields would otherwise read the same few keys through the translator chain again and
 * again. Lives for one {@see FormAnswerValidator::validate()} call only, never in the container.
 */
final class OnceReadFormTexts implements FormTextsInterface
{
    /** @var array<string, string> */
    private array $messages = [];

    public function __construct(private readonly FormTextsInterface $texts)
    {
    }

    public function text(string|array|null $text): string
    {
        return $this->texts->text($text);
    }

    public function message(FormValidationMessage $message): string
    {
        return $this->messages[$message->value] ??= $this->texts->message($message);
    }
}
