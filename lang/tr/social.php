<?php

return [

    /*
     * Social sign-in and account-deletion messages; see the English file.
     */

    'social_email_taken' => 'Bu e-posta adresiyle zaten bir hesap var. Giriş yapın ve sağlayıcıyı profilinizden bağlayın.',

    'social_email_unverified' => 'Sağlayıcınız bu e-posta adresini doğrulamamış. '
        . 'Bunun yerine e-posta adresinizle kaydolun.',

    'social_account_taken' => 'Bu sağlayıcı hesabı başka bir hesaba zaten bağlı.',

    'last_login_method' => 'Bu sizin tek giriş yönteminiz. Bunu kaldırmadan önce bir şifre ekleyin veya başka bir sağlayıcı bağlayın.',

    'provider_not_supported' => 'Bu sağlayıcı desteklenmiyor.',

    'platform_not_configured' => 'Bu sağlayıcı bu platformda yapılandırılmamış. Daha sonra tekrar deneyiniz.',

    'flow_expired' => 'Giriş yapma işleminiz çok uzun sürdü. Lütfen tekrar deneyiniz.',

    'invalid_identity' => 'Kimliğiniz doğrulanamadı. Tekrar deneyiniz.',

    'provider_email_missing' => 'Sağlayıcınız e-posta adresi sağlamadı. Başka bir sağlayıcı kullanınız veya e-posta ile kaydolunuz.',

    'password_already_set' => 'Hesabınızda zaten bir şifre ayarlanmış.',

    'owns_shared_teams' => 'Başka kişilerin de üye olduğu takımların sahibisiniz. Hesabınızı silmeden önce üyeleri çıkarın veya bu takımları silin.',

    'team_has_active_subscription' => 'Takımlarınızdan birinin aktif bir aboneliği var. Lütfen önce iptal ediniz.',

    'subscription_active' => 'Hesabınızın aktif bir aboneliği var. Hesabınızı silmeden önce aboneliği iptal ediniz.',

    'billing_release_failed' => 'Aboneliğiniz iptal edilemedi, bu yüzden hesabınız silinmek üzere planlanmadı. Biraz sonra tekrar deneyiniz.',

    'deletion_scheduled' => 'Hesabınız :days gün sonra silinecek. Silme işlemini iptal etmek için bu süre içinde yeniden giriş yapınız.',

    'deletion_immediate' => 'Hesabınız siliniyor. Bu işlem geri alınamaz.',

    'immediate_deletion_not_allowed' => 'Hesabınız hemen silinemez. Yalnızca silinmek üzere planlanabilir.',

    'deletion_cancelled' => 'Hesap silme işlemi iptal edildi. Hesabınız yeniden aktif.',

    'step_up_required' => 'Devam etmek için lütfen kimliğinizi onaylayınız.',

    'password_not_set' => 'Bu hesabın henüz bir şifresi yok. Değiştirmek yerine yeni bir şifre belirleyin.',

    'provider_unavailable' => 'Giriş sağlayıcısına ulaşılamadı. Lütfen daha sonra tekrar deneyin.',

    // The mailed confirmation that links a provider to an account holding its address.
    'social_link_confirmation_required' => 'Bu e-posta adresiyle bir hesap zaten var. Bağlamak için size e-postayla gönderdiğimiz bağlantıyı açın.',

    'social_link_sent' => 'Size yeni bir bağlantı gönderdik. E-postanızı kontrol edin.',

    'social_link_resend_too_soon' => 'Yeni bir e-posta istemeden önce lütfen bekleyin.',

    'social_link_unconfirmed' => 'Devam etmek için e-postadaki bağlantıyı açın.',

    'social_link_confirmed' => 'Hesaplarınız bağlandı. Devam etmek için uygulamaya dönün.',

    'social_link_invalid' => 'Bu bağlantı artık geçerli değil. Yenisini almak için tekrar giriş yapın.',

    'social_link_handle_invalid' => 'Bu giriş artık geçerli değil. Tekrar giriş yapın.',

    // The page behind the mailed link, for an application without a client page of its own.
    'link_page' => [
        'title' => 'Hesabınızı bağlayın',
        'confirm_heading' => 'Hesabınız bağlansın mı?',
        'confirm_body' => 'Yalnızca az önce giriş yapmayı siz denediyseniz onaylayın. Siz değilseniz bu sayfayı kapatın; hiçbir şey olmaz.',
        'confirm_button' => 'Bağla',
        'done_heading' => 'Hesaplar bağlandı',
        'done_body' => 'Devam etmek için uygulamaya dönün.',
        'invalid_heading' => 'Bağlantı artık geçerli değil',
        'invalid_body' => 'Yeni bir bağlantı almak için tekrar giriş yapın.',
        'taken_heading' => 'Zaten bağlı',
        'taken_body' => 'Bu sağlayıcı hesabı veya hesabınızdaki yeri zaten dolu.',
        'suspended_heading' => 'Hesap askıya alındı',
        'suspended_body' => 'Bu hesap askıda olduğu için hiçbir şey bağlanmadı.',
    ],

];
