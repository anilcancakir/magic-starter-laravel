{{--
    The pictures of an AI run as thumbnails, what was sent apart from what came back; each opens in full size in
    a new tab, through the panel route that checks who asks.

    Filament does not compile Tailwind for package views, so this view carries its own small stylesheet
    (prefixed `msl-pictures`).
--}}
@once
    <style>
        .msl-pictures { display: flex; flex-direction: column; gap: 16px; }
        .msl-pictures-side { margin: 0 0 8px; font-size: 13px; font-weight: 600; }
        .msl-pictures-list { display: flex; flex-wrap: wrap; gap: 12px; margin: 0; padding: 0; list-style: none; }
        .msl-pictures-item { width: 11rem; font-size: 12px; overflow-wrap: anywhere; }
        .msl-pictures-item img { display: block; width: 11rem; height: 11rem; object-fit: contain; border: 1px solid rgba(113, 113, 122, 0.25); border-radius: 8px; background: rgba(113, 113, 122, 0.08); }
        .msl-pictures-size { opacity: 0.65; }
    </style>
@endonce
<div class="msl-pictures">
    @foreach ($getState() as $side => $pictures)
        <div>
            <p class="msl-pictures-side">{{ __("magic-starter::admin_ai.view.{$side}") }}</p>
            <ul class="msl-pictures-list">
                @foreach ($pictures as $picture)
                    <li class="msl-pictures-item">
                        <a href="{{ $picture['url'] }}" target="_blank" rel="noopener">
                            <img src="{{ $picture['url'] }}" alt="{{ $picture['label'] ?? __("magic-starter::admin_ai.view.{$side}") }}" loading="lazy">
                        </a>
                        @if ($picture['label'] !== null)
                            <div>{{ $picture['label'] }}</div>
                        @endif
                        <div class="msl-pictures-size">{{ $picture['size'] }}</div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
</div>
