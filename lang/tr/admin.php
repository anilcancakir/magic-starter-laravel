<?php

return [

    /*
     * The sidebar's groups, in AdminNavigationGroup case order. The plugin's
     * `navigationGroup()` puts every package resource under one name instead.
     */
    'navigation_groups' => [
        'customers' => 'Müşteriler',
        'support' => 'Destek',
        'billing' => 'Faturalama',
        'ai' => 'Yapay zekâ',
        'communication' => 'İletişim',
        'operations' => 'Operasyon',
    ],

    // The code view a payload, a prompt or a trace is shown in.
    'code' => [
        'json' => 'JSON',
        'text' => 'Metin',
        'lines' => ':count satır|:count satır',
        'copy' => 'Kopyala',
        'copied' => 'Kopyalandı',
    ],

    'two_factor' => [
        // Shown where Filament's profile page lists second factors.
        'managed_in_app' => 'İki adımlı doğrulama uygulamadan açılıp kapatılır. Açıksa panel girişte kod ister.',
        'label' => 'Doğrulama uygulaması',
        'below_content' => 'Giriş yaparken hem burada hem uygulamada doğrulama uygulamanızdaki kod istenir.',
        'enabled' => 'Açık',
        'disabled' => 'Kapalı',
        'set_up' => 'Kur',
        'set_up_again' => 'Yeniden kur',
        'set_up_heading' => 'İki adımlı doğrulamayı kur',
        'set_up_description' => 'Devam etmek için siz olduğunuzu doğrulayın.',
        'replace_description' => 'Devam ettiğiniz anda mevcut doğrulayıcınız ve kurtarma kodlarınız geçersiz olur.',
        'replace_required_description' => 'Devam ettiğiniz anda mevcut doğrulayıcınız ve kurtarma kodlarınız geçersiz olur; yenisini sonraki sayfada kurarsınız.',
        'password' => 'Mevcut şifre',
        'current_code' => 'Doğrulama uygulamanızdaki kod',
        'continue' => 'Devam',
        'confirm_heading' => 'Tarayın ve onaylayın',
        'scan' => 'Bunu doğrulama uygulamanızla tarayın, ardından gösterdiği kodu girin.',
        'qr_alt' => 'Doğrulama uygulaması için QR kodu',
        'key' => 'Ya da bu anahtarı elle girin:',
        'code' => 'Kod',
        'confirm' => 'Onayla',
        'turned_on' => 'İki adımlı doğrulama açıldı.',
        'view_codes' => 'Kurtarma kodlarını göster',
        'view_codes_description' => 'Kurtarma kodlarınızı görmek için siz olduğunuzu doğrulayın.',
        'renew_codes' => 'Kurtarma kodlarını yenile',
        'renew_codes_description' => 'Mevcut kurtarma kodlarınız geçersiz olur.',
        'codes_renewed' => 'Kurtarma kodları yenilendi.',
        'codes_heading' => 'Kurtarma kodları',
        'codes_description' => 'Doğrulayıcınızı kaybederseniz her kod bir kez giriş yapmanızı sağlar. Güvenli bir yerde saklayın.',
        'done' => 'Tamam',
        'turn_off' => 'Kapat',
        'turn_off_heading' => 'İki adımlı doğrulamayı kapat',
        'turn_off_description' => 'Girişte artık kod istenmeyecek.',
        'turned_off' => 'İki adımlı doğrulama kapatıldı.',
        'no_proof' => 'Hesabınızın şifresi yok. İki adımlı doğrulamayı uygulamadan değiştirin.',
        'rate_limited' => 'Çok fazla deneme. :seconds saniye sonra tekrar deneyin.',
    ],

];
