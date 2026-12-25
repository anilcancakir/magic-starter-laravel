<?php

return [

    /*
     * The team invitation mail. A person without an account creates one from the
     * same Accept link, so the mail carries one button and no register button.
     */
    'invitation' => [
        'subject' => 'Takım Daveti',
        'greeting' => 'Merhaba!',
        'invited' => ':team takımına katılmaya davet edildiniz!',
        'no_account' => 'Daveti kabul etmek için aşağıdaki düğmeye tıklayın. '
            . 'Henüz hesabınız yoksa aynı bağlantıdan bir hesap oluşturabilirsiniz.',
        'action' => 'Daveti kabul edin',
        'discard' => 'Bu takıma davet edilmeyi beklemiyorsanız bu e-postayı yok sayabilirsiniz.',
    ],

    /*
     * The email verification mail.
     */
    'verify' => [
        'subject' => 'E-posta Adresinizi Doğrulayın',
        'intro' => 'E-posta adresinizi doğrulamak için lütfen aşağıdaki düğmeye tıklayın.',
        'action' => 'E-postanızı doğrulayın',
    ],

    /*
     * The one-time code mail. It goes to an address that may hold no account, so
     * it promises none, and the subject stays free of the code because mail logs
     * keep subjects.
     */
    'otp' => [
        'subject' => 'Giriş kodunuz',
        'code' => 'Giriş kodunuz: **:code**',
        'expires' => 'Kod yalnızca bir kez kullanılabilir ve :minutes dakika içinde geçerliliğini yitirir.',
        'discard' => 'Bu kodu siz istemediyseniz bu e-postayı yok sayabilirsiniz. Kodu kimseyle paylaşmayın.',
    ],

    /*
     * The mail that proves the address an account asked to move to, by a code or
     * by a link. The subject stays free of the code because mail logs keep subjects.
     */
    'pending_email' => [
        'subject' => 'Yeni e-posta adresinizi onaylayın',
        'code' => 'Bu e-posta adresini onaylama kodunuz: **:code**',
        'code_expires' => 'Kodu, değişikliği istediğiniz uygulamaya girin. '
            . 'Kod yalnızca bir kez kullanılabilir ve :minutes dakika içinde geçerliliğini yitirir.',
        'link' => 'Hesabınızda bu e-posta adresini kullanmak için lütfen aşağıdaki düğmeye tıklayın.',
        'action' => 'E-posta adresini onaylayın',
        'link_expires' => 'Bağlantı :minutes dakika içinde geçerliliğini yitirir. '
            . 'Siz bağlantıyı açana kadar hesabınızın mevcut adresi geçerli kalır.',
        'discard' => 'Bu değişikliği siz istemediyseniz bu e-postayı yok sayabilirsiniz. '
            . 'Kodu veya bağlantıyı kimseyle paylaşmayın.',
    ],

    /*
     * Sent instead of `pending_email` when another account holds the address. Its
     * reader owns that account and did not necessarily ask for anything.
     */
    'email_in_use' => [
        'subject' => 'Bu e-posta adresinin zaten bir hesabı var',
        'intro' => 'Birisi hesabını bu e-posta adresine taşımak istedi, ancak adres zaten bir hesaba ait. '
            . 'Hiçbir şey değişmedi.',
        'sign_in' => 'Bunu siz yaptıysanız bu adresi kullanan hesaba giriş yapın.',
        'discard' => 'Bunu siz yapmadıysanız bu e-postayı yok sayabilirsiniz.',
    ],

];
