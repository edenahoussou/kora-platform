<?php

namespace App\Modules\Notifications\Services\Sms;

use RuntimeException;
use Throwable;

final class MoovAfricaSmsException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?int $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromErrorCode(int $code, string $message): self
    {
        return new self("Moov Africa a rejeté l'envoi du SMS (code {$code} : {$message}).", $code);
    }

    public static function fromInvalidResponse(): self
    {
        return new self('Moov Africa a retourné une réponse invalide ou non parseable.');
    }

    public static function unavailable(?Throwable $previous = null): self
    {
        return new self('Moov Africa est indisponible pour le moment.', null, $previous);
    }

    public function errorCode(): ?int
    {
        return $this->errorCode;
    }

    public function shouldRetry(): bool
    {
        // Erreurs réseau/timeout : retenter. Erreur de base indisponible (25) : retenter.
        // Erreurs d'authentification ou de configuration : ne pas retenter.
        if ($this->errorCode === null) {
            return true;
        }

        return $this->errorCode === 25;
    }
}
