<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackTemplate;
use Illuminate\Validation\ValidationException;

/** Doc 21 Phase I2a: what a feedback page sent, as an answer keeps it - for a request's page (FeedbackPages) and a link's (FeedbackLinkPages). */
trait ReadsFeedbackAnswers
{
    /** Of $data, what $template asks - at least one of its questions answered, else back to the page at $back. */
    private function given(FeedbackTemplate $template, array $data, string $back): array
    {
        $given = [];

        foreach (FeedbackTemplate::ANSWERS as $question) {
            $value            = $template->asks($question) ? ($data[$question] ?? null) : null;
            $given[$question] = match (true) {
                $value === null || $value === ''        => null,
                $question === FeedbackTemplate::COMMENT => trim((string) $value) ?: null,
                default                                 => (int) $value,
            };
        }

        if (array_filter($given, fn ($value) => $value !== null) === []) {
            throw ValidationException::withMessages(['answers' => 'Answer at least one question.'])->redirectTo($back);
        }

        return $given;
    }
}
