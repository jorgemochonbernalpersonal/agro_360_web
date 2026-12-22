@php
    $analyticsId = ($loadsAnalytics ?? true) && ! \App\Http\Middleware\SecurityHeaders::urlCarriesSecret(request())
        ? 'GTM-NGTPTZSQ'
        : '';
@endphp

<div id="cookie-consent"
     hidden
     role="dialog"
     aria-label="{{ __('Consentimiento de cookies') }}"
     data-gtm-id="{{ $analyticsId }}"
     class="fixed bottom-4 left-4 right-4 sm:right-auto sm:max-w-sm z-[60] bg-white rounded-2xl border border-zinc-200 shadow-2xl p-5">
    <p class="text-sm text-zinc-700 leading-relaxed">
        {{ __('Usamos cookies técnicas para que la web funcione. Las cookies de analítica de Google solo se activan si las aceptas.') }}
        <a href="{{ route('cookies') }}" class="text-agro-700 font-semibold hover:underline">{{ __('Más información') }}</a>.
    </p>
    <div class="flex items-center gap-2 mt-4">
        <button type="button" data-consent="rejected"
                class="flex-1 px-4 py-2.5 rounded-lg bg-agro-700 text-white hover:bg-agro-600 transition-colors font-semibold text-sm">
            {{ __('Rechazar') }}
        </button>
        <button type="button" data-consent="accepted"
                class="flex-1 px-4 py-2.5 rounded-lg bg-agro-700 text-white hover:bg-agro-600 transition-colors font-semibold text-sm">
            {{ __('Aceptar') }}
        </button>
    </div>
</div>

<script>
(function () {
    const read = () => (document.cookie.match(/(?:^|; )agro365_consent=(accepted|rejected)/) || [])[1];
    const banner = () => document.getElementById('cookie-consent');

    const loadAnalytics = () => {
        const id = banner()?.dataset.gtmId;

        if (! id || window.agroAnalyticsLoaded) {
            return;
        }

        window.agroAnalyticsLoaded = true;
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });

        const script = document.createElement('script');
        script.async = true;
        script.src = 'https://www.googletagmanager.com/gtm.js?id=' + id;
        document.head.appendChild(script);
    };

    const removeAnalyticsCookies = () => {
        const labels = location.hostname.split('.');
        const domains = [''].concat(labels.map((label, index) => '; domain=.' + labels.slice(index).join('.')));

        document.cookie.split('; ')
            .map((pair) => pair.split('=')[0])
            .filter((name) => /^_(ga|gid|gat|gcl)/.test(name))
            .forEach((name) => domains.forEach((domain) => {
                document.cookie = name + '=; max-age=0; path=/' + domain;
            }));
    };

    const save = (choice) => {
        const secure = location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = 'agro365_consent=' + choice + '; max-age=15552000; path=/; SameSite=Lax' + secure;
        banner().hidden = true;
        window.dispatchEvent(new CustomEvent('cookie-consent-saved'));

        if (choice === 'accepted') {
            loadAnalytics();

            return;
        }

        removeAnalyticsCookies();

        if (window.agroAnalyticsLoaded) {
            location.reload();
        }
    };

    if (! window.agroConsentBound) {
        window.agroConsentBound = true;
        document.addEventListener('click', (event) => {
            const answer = event.target.closest('[data-consent]');

            if (answer) {
                save(answer.dataset.consent);
            } else if (event.target.closest('[data-consent-open]')) {
                banner().hidden = false;
            }
        });
    }

    const choice = read();
    banner().hidden = Boolean(choice);

    if (choice === 'accepted') loadAnalytics();
})();
</script>
