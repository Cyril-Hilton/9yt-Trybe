@once
<style>.trybe-language-menu{position:relative;flex-shrink:0}.trybe-language-menu>summary{display:flex;align-items:center;justify-content:center;gap:4px;min-height:44px;min-width:44px;list-style:none;cursor:pointer}.trybe-language-menu>summary::-webkit-details-marker{display:none}.trybe-language-menu:not([open])>.trybe-language-panel{display:none!important}.trybe-language-menu>.trybe-language-panel{position:absolute;right:0;top:calc(100% + 8px);width:min(300px,calc(100vw - 24px));padding:18px;box-sizing:border-box;background:rgba(246,245,240,.97)!important;color:#202127!important;border:1px solid #bdbdb8;border-radius:12px;box-shadow:0 18px 50px #0005;backdrop-filter:blur(20px);-webkit-backdrop-filter:blur(20px);z-index:10000;text-align:left;max-height:calc(100dvh - 100px);overflow:auto}.dark .trybe-language-menu>.trybe-language-panel{background:rgba(23,24,30,.97)!important;color:#f5f5f0!important;border-color:#ffffff40}.trybe-language-panel label{display:block;margin:0 0 10px;font-size:14px}.trybe-language-panel select{display:block;box-sizing:border-box;width:100%;min-height:44px;padding:10px 12px;font-size:16px;background:#fff;color:#202127;border:1px solid #999;border-radius:6px}.dark .trybe-language-panel select{background:#292a32;color:#f5f5f0;border-color:#777}.trybe-language-panel button[type=submit]{display:block;box-sizing:border-box;width:100%;min-height:44px;margin-top:12px;padding:10px 16px;background:#202127;color:#fff;border:1px solid #444;border-radius:6px;font-size:14px}.dark .trybe-language-panel button[type=submit]{background:#f2f1eb;color:#202127}.trybe-language-panel p{margin:12px 0 0!important;font-size:12px!important;line-height:1.5!important;color:inherit!important;opacity:.8}html[dir=rtl] .trybe-language-menu>.trybe-language-panel{right:auto;left:0;text-align:right}@media(max-width:600px){.trybe-language-menu>.trybe-language-panel,html[dir=rtl] .trybe-language-menu>.trybe-language-panel{position:fixed;left:12px;right:12px;top:80px;width:auto;max-width:none}.trybe-language-menu summary span{display:none}}
</style>
@endonce
@php($languageMenuId = 'trybe-language-' . \Illuminate\Support\Str::uuid())
<details class="trybe-language-menu" data-language-menu>
    <summary aria-label="{{ __('Choose language') }}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c5 5 5 13 0 18M12 3c-5 5-5 13 0 18"/></svg><span>{{ strtoupper(explode('-', app()->getLocale())[0]) }}</span></summary>
    <div class="trybe-language-panel glass-dropdown">
        <label for="{{ $languageMenuId }}">{{ __('Language') }}</label>
        <form method="POST" action="{{ route('language.update') }}">
        @csrf
        <select name="locale" onchange="this.form.requestSubmit()" id="{{ $languageMenuId }}" aria-describedby="{{ $languageMenuId }}-status" data-language-select>
            @foreach(config('localization.languages', []) as $code => $language)
                @php($released = in_array($code, config('localization.released_ui_locales', ['en']), true))
                @continue(!$released)
                <option value="{{ $code }}" {{ $code === app()->getLocale() ? 'selected' : '' }} {{ $released ? '' : 'disabled' }}>
                    {{ $language['native'] }}
                </option>
            @endforeach
        </select>
        <button type="submit" class="glass-btn-primary min-h-11 w-full mt-2">{{ __('Apply language') }}</button>
        </form>
        <p id="{{ $languageMenuId }}-status">{{ __('Your language choice is saved for future visits.') }}</p>
    </div>
</details>
