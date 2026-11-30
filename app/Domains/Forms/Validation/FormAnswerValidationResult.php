<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * What the server made of one submission: either the normalized answers or the errors of every field that failed.
 */
final readonly class FormAnswerValidationResult
{
    /**
     * @param  array<string, mixed>         $answers  every field of the schema by id, normalized; empty when it failed
     * @param  array<string, list<string>>  $errors   the messages of each failed field by id; empty when it passed
     */
    private function __construct(
        private array $answers,
        private array $errors,
    ) {
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    public static function passed(array $answers): self
    {
        return new self($answers, []);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function failed(array $errors): self
    {
        return new self([], $errors);
    }

    public function passes(): bool
    {
        return [] === $this->errors;
    }

    /**
     * Every field of the schema by id: an optional field left empty is null, an unticked checkbox false. Keys the
     * schema does not have are not here.
     *
     * @return array<string, mixed>
     */
    public function answers(): array
    {
        return $this->answers;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
