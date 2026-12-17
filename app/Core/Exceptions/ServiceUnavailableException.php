<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

final class ServiceUnavailableException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(503, 'SERVICE_UNAVAILABLE', $message);
    }
}
