{{-- Google reCAPTCHA v2 checkbox, shown only once RECAPTCHA_SITE_KEY and RECAPTCHA_SECRET_KEY are set. --}}
@php($recaptcha = app(\App\Services\RecaptchaService::class))
@if($recaptcha->enabled())
    <div class="g-recaptcha" data-sitekey="{{ $recaptcha->siteKey() }}"></div>
    @error('captcha')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
    <script src="https://www.google.com/recaptcha/api.js?hl=fr" async defer></script>
@endif
