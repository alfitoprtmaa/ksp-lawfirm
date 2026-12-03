<?php

namespace App\Exceptions;

use RuntimeException;

class LbhApiException extends RuntimeException
{
    public readonly int $statusCode;

    /** @var array<int, array{field?: string, message?: string}> */
    public readonly array $details;

    public readonly ?array $body;

    public function __construct(
        string $message,
        int $statusCode = 500,
        array $details = [],
        ?array $body = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->details = $details;
        $this->body = $body;
    }

    /**
     * Convert backend validation details into Laravel validator error bag format.
     *
     * @param array<string, string> $fieldMap Optional map from API field name to Laravel form field name
     * @return array<string, array<int, string>>
     */
    public function toValidationErrors(array $fieldMap = []): array
    {
        $errors = [];

        foreach ($this->details as $item) {
            if (!is_array($item)) {
                continue;
            }
            $field = (string) ($item['field'] ?? 'general');
            $field = $fieldMap[$field] ?? $field;
            $msg = (string) ($item['message'] ?? $this->getMessage());
            $errors[$field][] = $msg;
        }

        if (empty($errors)) {
            $errors['general'][] = $this->getMessage();
        }

        return $errors;
    }

    /**
     * Get a user-friendly combined error message (including first validation detail if available).
     */
    public function friendlyMessage(): string
    {
        if (!empty($this->details)) {
            $messages = [];
            foreach ($this->details as $item) {
                if (is_array($item) && !empty($item['message'])) {
                    $messages[] = (string) $item['message'];
                }
            }
            if (!empty($messages)) {
                return implode(' ', array_unique($messages));
            }
        }

        return $this->getMessage() ?: 'Terjadi kesalahan saat menghubungi server.';
    }
}
