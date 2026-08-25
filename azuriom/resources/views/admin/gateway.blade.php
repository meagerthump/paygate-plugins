<div class="row gx-3">
    <div class="mb-3 col-md-6">
        <label class="form-label" for="apiKeyInput">API key</label>
        <input type="text" class="form-control @error('api_key') is-invalid @enderror" id="apiKeyInput" name="api_key" value="{{ old('api_key', $gateway->data['api_key'] ?? '') }}" required>

        @error('api_key')
        <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
        @enderror
    </div>

    <div class="mb-3 col-md-6">
        <label class="form-label" for="apiSecretInput">API secret (webhook signing key)</label>
        <input type="text" class="form-control @error('api_secret') is-invalid @enderror" id="apiSecretInput" name="api_secret" value="{{ old('api_secret', $gateway->data['api_secret'] ?? '') }}" required>

        @error('api_secret')
        <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
        @enderror
    </div>
</div>

<div class="mb-3">
    <label class="form-label" for="baseUrlInput">Base URL</label>
    <input type="url" class="form-control @error('base_url') is-invalid @enderror" id="baseUrlInput" name="base_url" value="{{ old('base_url', $gateway->data['base_url'] ?? 'https://paygate.love') }}" placeholder="https://paygate.love">

    @error('base_url')
    <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
    @enderror
</div>

<div class="alert alert-info" role="alert">
    <i class="bi bi-info-circle"></i> Webhook URL (configured automatically per checkout): {{ route('shop.payments.notification', 'paygate') }}
</div>
