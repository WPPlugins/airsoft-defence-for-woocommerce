<?php

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce\Connector\Exception;

use RuntimeException;

/**
 * The SDK could not complete the HTTP exchange or decode a successful response.
 *
 * An API HTTP error is represented by ApiException. A JSON decoding failure may
 * be available as the previous exception.
 */
final class TransportException extends RuntimeException
{
}
