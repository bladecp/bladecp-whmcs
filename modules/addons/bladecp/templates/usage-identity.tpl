<style>{literal}
  .bladecp-usage-identity { display:grid; min-height:20rem; place-items:center; padding:3rem 1rem; }
  .bladecp-usage-identity__card { max-width:32rem; padding:2.25rem; text-align:center; width:100%; }
  .bladecp-usage-identity__brand { display:flex; justify-content:center; margin-bottom:1.25rem; }
  .bladecp-usage-identity__spinner { animation:bladecp-usage-identity-spin .85s linear infinite; border:3px solid #dbeafe; border-radius:50%; border-top-color:#2563eb; height:2.75rem; margin:0 auto 1.25rem; width:2.75rem; }
  @keyframes bladecp-usage-identity-spin { to { transform:rotate(360deg); } }
{/literal}</style>

{if $stripIdentityCallbackUrl}
<script>{literal}(function(){ if(window.history&&window.history.replaceState){window.history.replaceState(null,document.title,'index.php?m=bladecp&action=usage-identity');} })();{/literal}</script>
{/if}

<div class="bladecp-usage-identity">
  <section class="bladecp-usage-identity__card" role="status" aria-live="polite">
    <div class="bladecp-usage-identity__brand">{$partnerBrandLogoHtml|default:'' nofilter}</div>
    {if $redirectTo}
      <h1>{$usageText.ready|escape:'html'}</h1>
      <p><a class="btn btn-primary" id="bladecp-usage-identity-redirect" href="{$redirectTo|escape:'html'}">{$usageText.open|escape:'html'}</a></p>
      <script>{literal}(function(){var a=document.getElementById('bladecp-usage-identity-redirect');if(a){window.location.replace(a.href);}})();{/literal}</script>
    {elseif $identityRedirect}
      <div class="bladecp-usage-identity__spinner" aria-hidden="true"></div>
      <h1>{$usageText.title|escape:'html'}</h1><p>{$usageText.redirect|escape:'html'}</p>
      <script>{literal}(function(){window.location.replace('{/literal}{$identityRedirect|escape:'javascript'}{literal}');})();{/literal}</script>
    {elseif $usageError}
      <h1>{$usageText.title|escape:'html'}</h1>
      <p>{$usageError|escape:'html'}</p>
    {else}
      <h1>{$usageText.title|escape:'html'}</h1><p>{$usageText.text|escape:'html'}</p>
      <form method="post" action="index.php?m=bladecp&amp;action=usage-identity">
        <input type="hidden" name="token" value="{$token|escape:'html'}"><input type="hidden" name="bladecp_action" value="usage_identity_start"><input type="hidden" name="serviceid" value="{$serviceId|escape:'html'}">
        <button type="submit" class="btn btn-primary">{$usageText.button|escape:'html'}</button>
      </form>
    {/if}
  </section>
</div>
