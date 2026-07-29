{* Paygate payment-method settings (Administration → Payment methods → Configure) *}
<div class="control-group">
    <label class="control-label" for="paygate_api_key">{__("paygate.api_key")}</label>
    <div class="controls">
        <input type="text" id="paygate_api_key" name="payment_data[processor_params][api_key]" size="40" value="{$processor_params.api_key}" placeholder="pk_..." />
        <p class="muted">{__("paygate.api_key_hint")}</p>
    </div>
</div>
<div class="control-group">
    <label class="control-label" for="paygate_api_secret">{__("paygate.api_secret")}</label>
    <div class="controls">
        <input type="text" id="paygate_api_secret" name="payment_data[processor_params][api_secret]" size="40" value="{$processor_params.api_secret}" autocomplete="off" />
        <p class="muted">{__("paygate.api_secret_hint")}</p>
    </div>
</div>
<div class="control-group">
    <label class="control-label" for="paygate_base_url">{__("paygate.base_url")}</label>
    <div class="controls">
        <input type="text" id="paygate_base_url" name="payment_data[processor_params][base_url]" size="40" value="{if $processor_params.base_url}{$processor_params.base_url}{else}https://paygate.love{/if}" />
    </div>
</div>
