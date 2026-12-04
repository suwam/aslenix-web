<?php
declare(strict_types=1);

final class ApiError extends RuntimeException
{
    public function __construct(public int $status, string $message, public string $errorCode = 'ASLENIX_API')
    {
        parent::__construct($message);
    }
}
