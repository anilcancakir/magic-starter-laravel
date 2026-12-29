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
     * The mail that asks the owner of an address to connect a provider that signed in with it.
     */
    'social_link' => [
        'subject' => ':provider hesabınızı bağlayın',
        'intro' => 'Hesabı bulunan bu e-posta adresiyle :provider üzerinden giriş yapılmak istendi. '
            . ':provider hesabını bağlamak için aşağıdaki bağlantıyı açın.',
        'action' => ':provider ile bağla',
        'expires' => 'Bağlantı :minutes dakika içinde geçersiz olur.',
        'discard' => 'Bunu siz istemediyseniz bu e-postayı yok sayabilirsiniz. Onaylamadığınız sürece hiçbir şey olmaz. '
            . 'Bağlantıyı kimseyle paylaşmayın.',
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

    'pending_sign_up' => [
        'subject' => 'E-posta adresinizi onaylayın',
        'intro' => 'Hesabınızı oluşturmayı tamamlamak için lütfen aşağıdaki düğmeye tıklayın.',
        'action' => 'E-posta adresini onaylayın',
        'expires' => 'Bağlantı :minutes dakika içinde geçerliliğini yitirir.',
        'discard' => 'Kaydolan siz değilseniz bu e-postayı yok sayabilirsiniz. Bağlantı açılmadan hesap oluşturulmaz.',
    ],

    'pending_sign_up_reset' => [
        'subject' => 'Şifrenizi sıfırlayın',
        'intro' => 'Bir şifre belirleyip hesabınızı oluşturmayı tamamlamak için lütfen aşağıdaki düğmeye tıklayın.',
        'action' => 'Şifreyi sıfırla',
        'expires' => 'Bağlantı :minutes dakika içinde geçerliliğini yitirir.',
        'discard' => 'Bunu siz istemediyseniz bu e-postayı yok sayabilirsiniz.',
    ],

    /*
     * Sent instead of `pending_sign_up` when an account holds the address.
     */
    'sign_up_address_in_use' => [
        'subject' => 'Bu e-posta adresinin zaten bir hesabı var',
        'intro' => 'Birisi bu e-posta adresiyle kaydoldu, ancak adres zaten bir hesaba ait. '
            . 'Hiçbir şey değişmedi. Bunu siz yaptıysanız giriş yapın veya şifrenizi sıfırlayın.',
        'discard' => 'Bunu siz yapmadıysanız bu e-postayı yok sayabilirsiniz.',
    ],

];
