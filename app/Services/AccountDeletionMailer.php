<?php

namespace App\Services;

class AccountDeletionMailer extends SmtpMailer
{
    protected string $mailAction = 'auth';

    public function send(string $email, string $name, string $code, string $scope): void
    {
        $mail = $this->configuredMailer();
        $mail->addAddress($email, $name);
        $mail->Subject = 'Confirm permanent deletion of your MKPOS account';
        $warning = match ($scope) {
            'business' => 'This deletes your entire business, storefront, transaction history and all staff accounts. Your subscription access will end.',
            'account' => 'This deletes your staff account. The business and its transaction history will remain.',
            'customer' => 'This deletes your MKPOS Shops customer profile, addresses, favorites, reviews and chats. Shops keep their order records.',
        };
        $mail->AltBody = "Your MKPOS deletion code is $code. It expires in 10 minutes.\n\n$warning This cannot be undone.\n\nNever share this code, even with support. If you did not start this, do not enter the code. Change your password.";
        $mail->Body = nl2br(e($mail->AltBody));
        $mail->send();
    }
}
