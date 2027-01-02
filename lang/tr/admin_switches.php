<?php

return [

    /*
     * Remote switches: staff turn off a capability the host registered in code, for everyone or
     * for chosen platforms and builds. `orphaned` means the host no longer registers the key.
     */
    'navigation_label' => 'Uzaktan anahtarlar',
    'model_label' => 'uzaktan anahtar',
    'plural_model_label' => 'uzaktan anahtarlar',

    'platforms' => [
        'ios' => 'iOS',
        'android' => 'Android',
        'web' => 'Web',
    ],

    'states' => [
        'on' => 'Açık',
        'off' => 'Herkes için kapalı',
        'off_for_platforms' => 'Seçilen platformlarda kapalı',
        'orphaned' => 'Sahipsiz',
    ],

    'columns' => [
        'key' => 'Anahtar',
        'label' => 'Özellik',
        'status' => 'Durum',
        'platforms' => 'Platformlar',
        'builds' => 'Derlemeler',
        'updated_at' => 'Güncellendi',
    ],

    'builds' => [
        'between' => 'derleme :min ile :max arası',
        'from' => 'derleme :min ve sonrası',
        'until' => 'derleme :max ve öncesi',
    ],

    'fields' => [
        'key' => 'Özellik',
        'state' => 'Durum',
        'platforms' => 'Platformlar',
        'min_build' => 'İlk derleme',
        'max_build' => 'Son derleme',
        'builds_help' => 'Bu derleme dahildir. Bütün derlemeler için ikisini de boş bırakın.',
        'platforms_help' => 'Uygulamanın gönderdiği başlıklara göre belirlenir. Bir düzeltmeyi kademeli yaymak için '
            . 'kullanın, birini engellemek için değil: isteği gönderen her başlığı yazabilir.',
        'reason' => 'Kişiye gösterilen neden (:locale)',
    ],

    'actions' => [
        'create' => 'Bir özelliği kapat',
    ],

    'bulk' => [
        'turn_on' => [
            'label' => 'Aç',
            'heading' => 'Seçilen anahtarları aç',
            'description' => 'Bütün istemciler için açılacak: :switches. Varsa platform veya derleme aralığı ile '
                . 'neden temizlenir.',
            'submit' => 'Aç',
            'done' => ':count anahtar açıldı',
            'unchanged' => 'Değişecek bir şey yok',
            'unchanged_body' => 'Seçtiğin anahtarların hepsi zaten açık.',
        ],
        'turn_off' => [
            'label' => 'Kapat',
            'heading' => 'Seçilen anahtarları kapat',
            'description' => 'Bütün istemciler için kapatılacak: :switches. Varsa platform veya derleme aralığı '
                . 'ile neden silinir.',
            'submit' => 'Kapat',
            'done' => ':count anahtar kapatıldı',
            'unchanged' => 'Değişecek bir şey yok',
            'unchanged_body' => 'Seçtiğin anahtarların hepsi zaten herkes için kapalı.',
        ],
        'refused' => ':switch: :reason Seçilen anahtarların hiçbiri değiştirilmedi.',
    ],

    'history' => [
        'title' => 'Geçmiş',
        'created_at' => 'Ne zaman',
        'actor' => 'Kim',
        'old_state' => 'Önce',
        'new_state' => 'Sonra',
    ],

    'refusals' => [
        'unknown_key' => '[:key] adıyla kayıtlı bir anahtar yok, bu yüzden değiştirmenin bir etkisi olmaz.',
        'changed_since_loaded' => 'Siz bu sayfayı açtıktan sonra biri bu özelliği değiştirdi. '
            . 'Sayfayı yenileyin ve kaydetmeden önce onun değişikliğine bakın.',
    ],

];
