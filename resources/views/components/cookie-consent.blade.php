{{-- Cookie Consent Banner Component --}}
<div x-data="{
        show: false,
        hasConsent: localStorage.getItem('cookie_consent') !== null,

        init() {
            if (!this.hasConsent) {
                setTimeout(() => { this.show = true; }, 1000);
            }
        },

        acceptAll() {
            localStorage.setItem('cookie_consent', JSON.stringify({
                essential: true,
                analytics: true,
                marketing: true,
                functional: true,
                timestamp: new Date().toISOString()
            }));
            this.show = false;
        },

        acceptEssential() {
            localStorage.setItem('cookie_consent', JSON.stringify({
                essential: true,
                analytics: false,
                marketing: false,
                functional: false,
                timestamp: new Date().toISOString()
            }));
            this.show = false;
        }
    }"
    x-show="show"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="transform translate-y-full opacity-0"
    x-transition:enter-end="transform translate-y-0 opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="transform translate-y-0 opacity-100"
    x-transition:leave-end="transform translate-y-full opacity-0"
    x-cloak
    class="cookie-banner lunar-cookie show safe-area-bottom"
    role="dialog"
    aria-labelledby="cookie-title"
    aria-describedby="cookie-description">

    <div class="cookie-layout">
        <span class="cookie-phase" aria-hidden="true"></span>
        <div><p class="cookie-label">YOUR SPACE / YOUR CHOICE</p><h3 id="cookie-title">A little privacy, after dark.</h3><p id="cookie-description">Essential cookies keep the app working. Optional cookies support analytics, personalization and marketing. Choose what you’re comfortable with. <a href="{{ route('legal.cookies') }}">Read our cookie policy <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></a></p></div>
        <div class="cookie-actions"><button type="button" @click="acceptEssential()">Essential only</button><button type="button" class="cookie-accept" @click="acceptAll()">Accept all <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:middle;margin-left:6px;flex-shrink:0"><path d="M7 17 17 7M7 7h10v10"/></svg></button></div>
    </div>
</div>
