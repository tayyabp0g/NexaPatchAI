<?php

namespace App\Services;

use App\Models\User;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class VerificationEmailService
{
    public function send(User $user): bool
    {
        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return false;
        }
    }
}
