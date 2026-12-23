<?php

return [

    /*
     * AI çalıştırma günlüğü: bir uygulamanın kaydettiği her model çağrısı, en
     * yeniden eskiye, salt okunur. Saklama süresi prune komutunun işi.
     */
    'navigation_label' => 'AI çalıştırmaları',
    'model_label' => 'AI çalıştırması',
    'plural_model_label' => 'AI çalıştırmaları',

    'columns' => [
        'started_at' => 'Başlangıç',
        'finished_at' => 'Bitiş',
        'feature' => 'Özellik',
        'source' => 'Prompt kaynağı',
        'status' => 'Durum',
        'team' => 'Ekip',
        'subject' => 'Konu',
        'provider' => 'Sağlayıcı',
        'model' => 'Model',
        'attempts_count' => 'Deneme',
        'input_tokens' => 'Girdi token',
        'output_tokens' => 'Çıktı token',
        'cache_read_tokens' => 'Önbellek okuma token',
        'cache_write_tokens' => 'Önbellek yazma token',
        'reasoning_tokens' => 'Akıl yürütme token',
        'cost_usd' => 'Maliyet (USD)',
        'cost_source' => 'Maliyet kaynağı',
        'duration_ms' => 'Süre (ms)',
        'error_class' => 'Hata sınıfı',
        'prompt_hash' => 'Prompt özeti',
        'settings_hash' => 'Ayar özeti',
        'source_run_id' => 'Yeniden kullanılan çalıştırma',
    ],

    'statuses' => [
        'running' => 'Çalışıyor',
        'succeeded' => 'Başarılı',
        'failed' => 'Başarısız',
        'cache_hit' => 'Önbellekten',
        'abandoned' => 'Yarım kaldı',
    ],

    'sources' => [
        'code' => 'Kod',
        'override' => 'Geçersiz kılma',
        'preview' => 'Deneme',
    ],

    'filters' => [
        'feature' => 'Özellik',
        'status' => 'Durum',
        'team' => 'Ekip',
        'started_from' => 'Başlangıç',
        'started_until' => 'Bitiş',
    ],

    'view' => [
        'metadata' => 'Üst veri',
        'bodies' => 'İçerikler',
        'bodies_pruned' => 'İçerikler :date tarihinde temizlendi.',
        'instructions' => 'Yönergeler',
        'input' => 'Girdi',
        'context' => 'Bağlam',
        'tools' => 'Araçlar',
        'output' => 'Çıktı',
        'structured' => 'Yapılandırılmış çıktı',
        'error_message' => 'Hata',
        'attempts' => 'Denemeler',
    ],

    'attempts' => [
        'attempt' => '#',
        'http_status' => 'HTTP durumu',
        'tool_calls' => 'Araç çağrıları',
        'error' => 'Hata',
    ],

    'widget' => [
        'runs' => 'AI çalıştırmaları (son :days gün)',
        'failed' => 'Başarısız payı (son :days gün)',
        'cost' => 'AI maliyeti (son :days gün)',
        'cache_hit_rate' => 'Önbellek isabet oranı (son :days gün)',
        'preview_cost' => 'Prompt denemeleri, dahil değil: :cost',
    ],

    /*
     * Bir prompt geçersiz kılma kaydedilirken ya da denenirken çıkan retler;
     * her biri kendi alanına bağlanır. `missing_phrases` gövdenin düşürdüğü her
     * ifadeyi sayar, çünkü uygulamanın ayrıştırıcısı ya da enjeksiyon çiti
     * onlara dayanır. Son dördü yalnızca denemeye aittir.
     */
    'refusals' => [
        'unknown_key' => '[:key] adıyla kayıtlı bir prompt yok.',
        'blank_body' => 'Prompt gövdesi boş olamaz.',
        'body_too_long' => 'Prompt gövdesi :max karakterden uzun olamaz.',
        'default_changed' => 'Bu promptun koddaki varsayılanı siz düzenlerken değişti. '
            . 'Yeniden yükleyip yeni varsayılanı gözden geçirin, sonra kaydedin.',
        'changed_since_loaded' => 'Bu prompt siz açtıktan sonra başka biri tarafından kaydedildi ya da kaldırıldı. '
            . 'Metninizi kopyalayın, sayfayı yeniden yükleyip tekrar deneyin.',
        'missing_phrases' => 'Gövde şu ifadeleri korumalıdır: :phrases.',
        'blank_sample' => 'Örnek girdi boş olamaz.',
        'sample_too_long' => 'Örnek girdi :max karakterden uzun olamaz.',
        'preview_limit' => 'Saatlik deneme sınırına ulaştınız (:limit). :minutes dk sonra yeniden deneyin.',
        'preview_failed' => 'Deneme başarısız oldu. Hata bildirildi; daha sonra yeniden deneyin.',
    ],

    /*
     * Prompt tezgahı: personel, uygulamanın kodda kaydettiği bir promptun gövdesini değiştirir.
     * `stale` koddaki varsayılanın düzenlemeden sonra değiştiğini, `incomplete` gövdede
     * zorunlu bir ifadenin eksik olduğunu, `orphaned` uygulamanın anahtarı artık
     * kaydetmediğini gösterir.
     */
    'prompts' => [
        'navigation_label' => 'AI promptları',
        'model_label' => 'AI promptu',
        'plural_model_label' => 'AI promptları',

        'columns' => [
            'key' => 'Anahtar',
            'label' => 'Prompt',
            'status' => 'Durum',
            'updated_at' => 'Güncellendi',
        ],

        'statuses' => [
            'current' => 'Güncel',
            'stale' => 'Eskimiş',
            'incomplete' => 'Eksik',
            'orphaned' => 'Sahipsiz',
        ],

        'fields' => [
            'key' => 'Prompt',
            'body' => 'Gövde',
            'diff' => 'Koddaki varsayılana göre değişiklikler',
            'reviewed' => 'Yeni koddaki varsayılana göre farkı gözden geçirdim',
            'default_body' => 'Koddaki varsayılan',
            'boundary' => 'Sınır bloğu (her zaman eklenir, düzenlenemez)',
            'sample_input' => 'Örnek girdi',
            'answer' => 'Yanıt',
            'run' => 'AI çalıştırması',
            'last_removal' => 'Son geçersiz kılma kaldırıldı',
        ],

        'validation' => [
            'reviewed' => 'Yeni koddaki varsayılana göre farkı gözden geçirdiğinizi onaylamak için kutuyu işaretleyin.',
        ],

        'diff' => [
            'from' => 'koddaki varsayılan',
            'to' => 'geçersiz kılma',
            'identical' => 'Gövde koddaki varsayılanla aynı.',
            'current' => 'şu anki gövde',
            'version' => 'bu sürüm',
        ],

        'versions' => [
            'title' => 'Sürümler',
            'created_at' => 'Değiştirildi',
            'saved_by' => 'Değiştiren',
            'unknown_author' => 'Bilinmiyor',
            'change' => 'Değişiklik',
            // Anahtarlar `AiPromptOverrideChange` değerleridir.
            'changes' => [
                'saved' => 'Kaydedildi',
                'removed' => 'Kaldırıldı',
            ],
            'removal' => 'Kaldıran: :user, tarih: :date',
            'diff_current' => 'Geri yüklemenin şu anki gövdede değiştireceği yerler',
            'restore' => [
                'label' => 'Bu sürümü geri yükle',
                'heading' => 'Bu sürüm geri yüklensin mi?',
                'description' => 'Gövdesi yeni bir sürüm olarak kaydedilir ve bir sonraki çağrıdan itibaren geçerli '
                    . 'olur. Düzenleyicideki kaydedilmemiş değişiklikler kaybolur.',
                'success' => 'Sürüm geri yüklendi.',
            ],
        ],

        'actions' => [
            'create' => 'Bir promptu geçersiz kıl',
            'download' => 'Gövdeyi indir',
            'preview' => [
                'label' => 'Bu gövdeyi dene',
                'heading' => 'Kaydedilmemiş gövdeyi dene',
                'description' => 'Düzenleyicideki gövdeyi sınır bloğuyla birlikte örnek girdinizle çalıştırır. '
                    . 'Gövde geçersiz kılma olarak kaydedilmez ve yanıtı hiçbir kullanıcı görmez. Açıksa '
                    . 'AI çalıştırma günlüğü promptu, örnek girdiyi ve yanıtı saklar.',
                'submit' => 'Çalıştır',
            ],
            'promoted' => [
                'label' => 'Koda taşındı, sil',
                'heading' => 'Bu geçersiz kılma silinsin mi?',
                'description' => 'Gövde koddaki varsayılana taşındığında kullanın. Prompt, bir sonraki çağrıdan '
                    . 'itibaren yine koddaki varsayılanıyla yanıt verir.',
                'success' => 'Geçersiz kılma silindi.',
            ],
        ],
    ],

    /*
     * Model ayarları tezgahı: personel, uygulamanın kodda kaydettiği bir AI görevinin modelini, yedek
     * modelini ve sınırlarını seçer. `not_applied` kaydın bir değeri artık kabul etmediğini, bu yüzden
     * koddaki varsayılanların yanıt verdiğini; `defaults` personelin göreve onları geri verdiğini
     * gösterir. `refusals`, `statuses` ve `changes` altındaki anahtarlar enum değerleridir.
     */
    'models' => [
        'navigation_label' => 'AI modelleri',
        'model_label' => 'AI model ayarı',
        'plural_model_label' => 'AI model ayarları',

        'fields' => [
            'key' => 'görev',
            'model' => 'model',
            'fallback' => 'yedek model',
            'max_tokens' => 'azami token',
            'temperature' => 'sıcaklık',
            'loaded_version' => 'açılan sürüm',
        ],

        'labels' => [
            'key' => 'Görev',
            'label' => 'Ad',
            'status' => 'Durum',
            'model' => 'Model',
            'fallback' => 'Yedek model',
            'max_tokens' => 'Azami token',
            'temperature' => 'Sıcaklık',
            'updated_at' => 'Güncellendi',
            'notice' => 'Not',
            'in_force' => 'Geçerli ayarlar',
            'code_defaults' => 'Koddaki varsayılanlar',
            'hash' => 'Ayar özeti',
            'version' => 'Sürüm',
            'change' => 'Değişiklik',
            'changed_by' => 'Değiştiren',
            'changed_at' => 'Değiştirildi',
        ],

        'hints' => [
            'fallback' => 'Model yanıt veremediğinde denenir. Yedek istemiyorsanız boş bırakın.',
            'max_tokens' => '1 ile :max arasında.',
            'temperature' => '0 ile :max arasında, en çok iki ondalık. Sağlayıcının kendi değeri için boş bırakın.',
        ],

        'none' => 'yok',
        'summary' => 'Model: :model, yedek model: :fallback, azami token: :max_tokens, sıcaklık: :temperature',

        'statuses' => [
            'current' => 'Uygulanıyor',
            'defaults' => 'Koddaki varsayılanlar',
            'not_applied' => 'Uygulanmıyor',
            'orphaned' => 'Sahipsiz',
        ],

        'notices' => [
            'defaults' => 'Bu görev koddaki varsayılanlarla çalışıyor. Kaydederseniz onların yerine geçer.',
            'not_applied' => 'Bu ayarlar uygulanmıyor, koddaki varsayılanlar yanıt veriyor. :reasons',
            'orphaned' => 'Uygulama bu görevi artık kaydetmiyor, bu yüzden ayarlar hiç uygulanmaz.',
        ],

        'refusals' => [
            'unknown_key' => '[:key] adıyla kayıtlı bir AI görevi yok.',
            'model_not_allowed' => 'Bu görev seçilen modele izin vermiyor.',
            'fallback_not_allowed' => 'Bu görev seçilen yedek modele izin vermiyor.',
            'fallback_is_model' => 'Yedek model, modelin kendisi olamaz.',
            'max_tokens_out_of_range' => 'Azami token 1 ile :max arasında olmalıdır.',
            'temperature_out_of_range' => 'Sıcaklık 0 ile :max arasında ve en çok iki ondalıklı olmalıdır.',
            'temperature_not_accepted' => 'Bu görev sıcaklık almıyor.',
            'changed_since_loaded' => 'Bu ayarlar siz düzenlerken değişti. Sayfayı yeniden yükleyip tekrar deneyin.',
        ],

        'changes' => [
            'saved' => 'Kaydedildi',
            'restored' => ':version. sürüm geri yüklendi',
            'reset' => 'Koddaki varsayılanlara dönüldü',
        ],

        'actions' => [
            'create' => 'Bir görevin ayarlarını değiştir',
            'reset' => [
                'label' => 'Koddaki varsayılanlara dön',
                'heading' => 'Koddaki varsayılanlara dönülsün mü?',
                'description' => 'Görev bir sonraki çağrıdan itibaren koddaki varsayılanlarıyla yanıt verir. '
                    . 'Geçmiş silinmez, içindeki her sürüm geri yüklenebilir.',
                'success' => 'Görev koddaki varsayılanlarına döndü.',
            ],
            'restore' => [
                'label' => 'Geri yükle',
                'heading' => ':version. sürüm geri yüklensin mi?',
                'success' => 'Sürüm geri yüklendi.',
            ],
        ],

        'history' => 'Geçmiş',
    ],

];
