<?php
namespace MoneyPulse;

class MoneyPulseException extends \Exception
{
    private string $errorCode;

    public function __construct(string $message, int $httpCode = 0, string $errorCode = 'unknown')
    {
        parent::__construct($message, $httpCode);
        $this->errorCode = $errorCode;
    }

    /** Code renvoyé par l'API (ex. EMAIL_NOT_VERIFIED) ou par le SDK (network_error, invalid_signature…). */
    public function getErrorCode(): string { return $this->errorCode; }
    public function getHttpCode(): int { return $this->getCode(); }
}
