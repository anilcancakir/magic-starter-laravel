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
        'changed_since_loaded' => 'Bu prompt siz açtıktan sonra başka biri tarafından kaydedildi. '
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
            'created_at' => 'Kaydedildi',
            'saved_by' => 'Kaydeden',
            'unknown_author' => 'Bilinmiyor',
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
                    . 'Hiçbir şey kaydedilmez ve yanıtı hiçbir kullanıcı görmez.',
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

];
