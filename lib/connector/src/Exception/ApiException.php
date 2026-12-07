<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce\Connector\Exception;

use RuntimeException;

/**
 * The API returned an HTTP status outside the successful 2xx range.
 *
 * The message contains the status only. Inspect response for structured details
 * when it is appropriate to handle the API's error data.
 */
final class ApiException extends RuntimeException
{
    /**
     * Create an API exception from an HTTP response.
     *
     * @param int $statusCode HTTP response status.
     * @param array<array-key, mixed>|null $response Decoded JSON error, if available.
     * @param string|null $retryAfter Server advice as delta seconds or an HTTP date.
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly ?array $response,
        public readonly ?string $retryAfter,
    ) {
        parent::__construct("Airsoft Defence API returned HTTP {$statusCode}.", $statusCode);
    }
}
