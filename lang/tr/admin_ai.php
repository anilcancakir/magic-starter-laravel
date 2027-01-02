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
        'started_by' => 'Başlatan',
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
        'pictures' => 'Görseller',
        'attempts' => 'Denemeler',
    ],

    'attempts' => [
        'attempt' => '#',
        'http_status' => 'HTTP durumu',
        'tool_calls' => 'Araç çağrıları',
        'error' => 'Hata',
        'arguments' => 'Argümanlar',
        'result' => 'Sonuç',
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
            'example' => 'Bir örnekle doldur',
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
                    . 'AI çalıştırma günlüğü promptu saklar; örnek girdiyi ve yanıtı da, uygulama maskelemiyorsa.',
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

    /*
     * Yapay zekâ işleri: uygulamanın kodda kaydettiği her iş için bir satır ve bir sayfa.
     */
    'tasks' => [
        'navigation_label' => 'Yapay zekâ işleri',
        'model_label' => 'Yapay zekâ işi',
        'plural_model_label' => 'Yapay zekâ işleri',
        'empty' => 'Uygulama hiç yapay zekâ işi kaydetmiyor.',

        'columns' => [
            'label' => 'Ad',
            'state' => 'Açık/kapalı',
            'model' => 'Model',
            'changed' => 'Personelin değiştirdiği',
            'next_start' => 'Sonraki başlangıç',
            'last_run' => 'Son çalışma',
            'runs' => 'Çalışma (:days gün)',
            'failed' => 'Başarısız (:days gün)',
            'cost' => 'Maliyet (:days gün)',
            'cache' => 'Önbellekten giriş (:days gün)',
        ],

        'states' => [
            'on' => 'Açık',
            'off' => 'Kapalı',
            'faulty' => 'Hatalı',
        ],

        'fault' => 'Kayıtlı değil: :parts',
        'unreadable' => 'Bu iş okunamadı. Hata bildirildi.',
        'code_default' => 'Koddaki varsayılan',
        'no_runs' => 'Henüz çalışma yok.',

        'parts' => [
            'prompt' => 'Prompt',
            'model' => 'Model',
            'limits' => 'Sınırlar',
            'schedule' => 'Zamanlama',
        ],

        'fault_parts' => [
            'prompt' => 'prompt [:key]',
            'model' => 'model [:key]',
            'switch' => 'anahtar [:key]',
            'task' => 'iş [:key]',
        ],

        'sources' => [
            'code' => 'Kod',
            'override' => 'Personel ayarı',
        ],

        'sections' => [
            'about' => 'İş',
            'prompt' => 'Prompt',
            'model' => 'Model',
            'switch' => 'Uzaktan anahtar',
            'limits' => 'Sınırlar',
            'schedule' => 'Zamanlama',
            'runs' => 'Son çalışmalar',
        ],

        'labels' => [
            'description' => 'Ne yapar',
            'key' => 'Anahtar',
            'open_runs' => 'Açık çalışma',
            'covers' => 'Kapsadığı işler',
            'fault' => 'Hata',
            'in_force' => 'Yürürlükte',
            'source' => 'Kaynak',
            'spent_today' => 'Bugün harcanan (UTC)',
            'schedule' => 'Kendiliğinden çalışma',
        ],

        'limits' => [
            'none' => 'Sınır yok',
            'max_steps' => 'En fazla adım',
            'max_tokens' => 'Bir çalışmada en fazla token',
            'max_run_cost_usd' => 'Bir çalışmanın en fazla maliyeti',
            'max_day_cost_usd' => 'Bir günün en fazla maliyeti',
            'hint' => 'En fazla :cap. Koddaki varsayılan için boş bırakın.',
            'changed' => 'Personel değiştirdi; koddaki varsayılan :default.',
            'not_applied' => 'Kayıtlı :value değeri işin izin verdiğinden büyük, uygulanmıyor.',
        ],

        'schedule' => [
            'none' => 'Zamanlanmamış',
            'daily_at' => 'Her gün saat :hour',
            'every_hours' => '{1} Her saat|[2,*] :hours saatte bir',
            'mode' => 'Zamanlama',
            'default' => 'Koddaki varsayılan (:schedule)',
            'off' => 'Kapalı',
            'daily' => 'Günde bir',
            'hours' => 'Birkaç saatte bir',
            'hour' => 'Saat',
            'every' => 'Başlangıçlar arası saat',
            'changed' => 'Personel değiştirdi; koddaki varsayılan: :default.',
        ],

        'actions' => [
            'open' => 'Aç',
            'all_runs' => 'Tüm çalışmalar',
            'all_runs_of' => ':feature için tüm çalışmalar',
            'save' => 'Kaydet',
            'saved' => 'Kaydedildi.',
            'run' => [
                'label' => 'Şimdi çalıştır',
                'heading' => 'Bu iş şimdi çalıştırılsın mı?',
                'submit' => 'Çalıştır',
                'success' => 'İş başlatıldı.',
                'no_limit' => 'Bu iş için günlük sınır yok.',
                'spent_unknown' => 'Günlük sınır: :limit. Bugün harcanan kaydedilmiyor.',
                'left' => 'Günlük sınır: :limit. Bugün harcanan: :spent. Kalan: :left.',
                'open' => 'Şu an açık bir çalışma var.',
            ],
            'limits' => [
                'label' => 'Sınırları düzenle',
                'description' => 'Uygulama bunları çağrıdan önce okur. Kaydedilen değer sonraki çağrıda geçerlidir.',
            ],
            'schedule' => [
                'label' => 'Zamanlamayı düzenle',
                'description' => 'Saatler :timezone dilimindedir. Kaydedilen zamanlama sonraki dakikadan itibaren geçerlidir.',
            ],
            'reset' => [
                'label' => 'Koddaki varsayılanlara dön',
                'heading' => 'Sınırlar ve zamanlama sıfırlansın mı?',
                'description' => 'İş yeniden koddaki sınırlarıyla yanıt verir ve koddaki zamanlamayla çalışır.',
                'success' => 'İş koddaki varsayılanlarına döndü.',
            ],
        ],

        'refusals' => [
            'unknown_key' => 'Bu anahtarla kayıtlı bir yapay zekâ işi yok.',
            'faulty' => 'İş, uygulamanın kaydetmediği bir şeyi adlandırıyor; başlatılamaz.',
            'no_run' => 'Uygulama bu iş için buradan başlatma yolu vermiyor.',
            'switched_off' => 'İş kapalı.',
            'too_soon' => 'Bu iş az önce elle başlatıldı. Bir dakika sonra yeniden deneyin.',
            'changed_since_loaded' => 'Siz düzenlerken bu iş değişti. Sayfayı yenileyip yeniden deneyin.',
            'no_limit' => 'Bu işin böyle bir sınırı yok.',
            'count' => '1 veya daha büyük bir tam sayı girin.',
            'cost' => 'En fazla sekiz ondalıklı bir dolar tutarı girin.',
            'above_cap' => 'Bu işin izin verdiği en yüksek değer :cap.',
            'schedule' => 'Bir iş en sık saatte bir çalışır: kapalı, günde bir ya da birkaç saatte bir seçin.',
            'not_schedulable' => 'Bu iş zamanlama almıyor.',
        ],
    ],

];
