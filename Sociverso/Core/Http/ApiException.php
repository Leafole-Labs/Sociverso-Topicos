<?php
declare(strict_types=1);

namespace Sociverso\Core\Http;

class ApiException extends \RuntimeException {
    public string $errorCode;
    public int $statusCode;
    public array $details;

    public function __construct(string $errorCode, string $message, int $statusCode = 400, array $details = []) {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->statusCode = $statusCode;
        $this->details = $details;
    }
}
