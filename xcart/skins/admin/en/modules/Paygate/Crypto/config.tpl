{* vim: set ts=2 sw=2 sts=2 et: *}

{**
 * Paygate crypto payments configuration page
 *
 * @author    Paygate <support@paygate.love>
 * @link      https://paygate.love/
 *}

<table cellspacing="1" cellpadding="5" class="settings-table">

  <tr>
    <td class="setting-name">
      <label for="settings_api_key">{t(#Paygate API key#)}</label>
    </td>
    <td>
      <input type="text" id="settings_api_key" name="settings[api_key]" value="{paymentMethod.getSetting(#api_key#)}" class="field-required" />
    </td>
  </tr>

  <tr>
    <td class="setting-name">
      <label for="settings_api_secret">{t(#Paygate API secret (webhook signing)#)}</label>
    </td>
    <td>
      <input type="text" id="settings_api_secret" name="settings[api_secret]" value="{paymentMethod.getSetting(#api_secret#)}" class="field-required" />
    </td>
  </tr>

  <tr>
    <td class="setting-name">
      <label for="settings_base_url">{t(#Paygate base URL#)}</label>
    </td>
    <td>
      <input type="text" id="settings_base_url" name="settings[base_url]" value="{paymentMethod.getSetting(#base_url#)}" class="field-required" />
    </td>
  </tr>

</table>
