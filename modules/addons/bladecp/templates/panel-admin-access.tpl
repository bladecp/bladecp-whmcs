<style>{literal}
  .bladecp-panel-access {
    --bcp-panel-surface: #fff;
    --bcp-panel-border: #e2e8f0;
    --bcp-panel-ink: #0f172a;
    --bcp-panel-muted: #64748b;
    --bcp-panel-accent: #4f46e5;
    --bcp-panel-track: #e0e7ff;
    display: grid;
    min-height: 24rem;
    place-items: center;
    padding: 3rem 1rem;
  }
  .bladecp-panel-access__card {
    background: var(--bcp-panel-surface);
    border: 1px solid var(--bcp-panel-border);
    border-radius: 1.25rem;
    box-shadow: 0 16px 44px rgba(15, 23, 42, .10);
    max-width: 33rem;
    padding: 2.5rem;
    text-align: center;
    width: 100%;
  }
  .bladecp-panel-access__brand { color: var(--bcp-panel-ink); margin: 0 0 2rem; }
  .bladecp-panel-access__spinner {
    animation: bladecp-panel-access-spin .8s linear infinite;
    border: 3px solid var(--bcp-panel-track);
    border-radius: 999px;
    border-top-color: var(--bcp-panel-accent);
    height: 3rem;
    margin: 0 auto 1.5rem;
    width: 3rem;
  }
  .bladecp-panel-access #bladecp-panel-access-card .bladecp-panel-access__title { color: var(--bcp-panel-ink); font-size: 1.45rem; font-weight: 700; margin: 0 0 .65rem; }
  .bladecp-panel-access__copy { color: var(--bcp-panel-muted); margin: 0; }
  .bladecp-panel-access__copy + .bladecp-panel-access__copy { margin-top: .75rem; }
  .bladecp-panel-access__fallback { margin-top: 1.5rem; }
  .bladecp-panel-access__action {
    background: var(--bcp-panel-accent) !important;
    border-color: var(--bcp-panel-accent) !important;
    border-radius: .65rem;
    font-weight: 600;
    min-height: 2.7rem;
    padding: .6rem 1.15rem;
  }
  @keyframes bladecp-panel-access-spin { to { transform: rotate(360deg); } }
  @media (prefers-reduced-motion: reduce) { .bladecp-panel-access__spinner { animation: none; } }
  @media (max-width: 575px) { .bladecp-panel-access { min-height: 19rem; padding: 1.5rem .875rem; } .bladecp-panel-access__card { padding: 2rem 1.35rem; } .bladecp-panel-access__action { display: inline-flex; justify-content: center; width: 100%; } }
  @media (prefers-color-scheme: dark) {
    .bladecp-panel-access { --bcp-panel-surface: #151827; --bcp-panel-border: #30374e; --bcp-panel-ink: #f8fafc; --bcp-panel-muted: #b7c0d2; --bcp-panel-accent: #818cf8; --bcp-panel-track: #30375b; }
  }
  html.dark .bladecp-panel-access, html[data-theme="dark"] .bladecp-panel-access, body.dark .bladecp-panel-access, body[data-theme="dark"] .bladecp-panel-access { --bcp-panel-surface: #151827; --bcp-panel-border: #30374e; --bcp-panel-ink: #f8fafc; --bcp-panel-muted: #b7c0d2; --bcp-panel-accent: #818cf8; --bcp-panel-track: #30375b; }
  html.light .bladecp-panel-access, html[data-theme="light"] .bladecp-panel-access, body.light .bladecp-panel-access, body[data-theme="light"] .bladecp-panel-access { --bcp-panel-surface: #fff; --bcp-panel-border: #e2e8f0; --bcp-panel-ink: #0f172a; --bcp-panel-muted: #64748b; --bcp-panel-accent: #4f46e5; --bcp-panel-track: #e0e7ff; }
{/literal}</style>

<div class="bladecp-panel-access">
  <section id="bladecp-panel-access-card" class="bladecp-panel-access__card" {if !$panelError}role="status" aria-live="polite" aria-busy="true"{/if}>
    <div class="bladecp-panel-access__brand">{$panelLogoHtml|default:'' nofilter}</div>
    {if $panelError}
      <h1 class="bladecp-panel-access__title">{$panelText.failed_title|escape:'html'}</h1>
      <p class="bladecp-panel-access__copy">{$panelError|escape:'html'}</p>
      <p class="bladecp-panel-access__copy">{$panelText.close_tab|escape:'html'}</p>
    {elseif $panelUrl && $panelCode}
      <div class="bladecp-panel-access__spinner" aria-hidden="true"></div>
      <h1 class="bladecp-panel-access__title">{$panelText.opening_title|escape:'html'}</h1>
      <p class="bladecp-panel-access__copy">{$panelText.opening_text|escape:'html'}</p>
      {* The Panel receives one POST field, code. The form is built by the
         script so the WHMCS form token never travels to another site. *}
      <div id="bladecp-panel-access-handoff" data-action="{$panelUrl|escape:'html'}" data-code="{$panelCode|escape:'html'}" hidden></div>
      <p class="bladecp-panel-access__fallback"><button type="button" id="bladecp-panel-access-continue" class="btn btn-primary bladecp-panel-access__action" hidden>{$panelText.continue|escape:'html'}</button></p>
      <noscript><p class="bladecp-panel-access__copy">{$panelText.no_script|escape:'html'}</p></noscript>
      <script>{literal}(function(){
        var handoff = document.getElementById('bladecp-panel-access-handoff');
        var button = document.getElementById('bladecp-panel-access-continue');
        var sent = false;
        function openPanel() {
          if (sent || !handoff) return;
          sent = true;
          var form = document.createElement('form');
          form.method = 'post';
          form.action = handoff.getAttribute('data-action');
          var field = document.createElement('input');
          field.type = 'hidden';
          field.name = 'code';
          field.value = handoff.getAttribute('data-code');
          form.appendChild(field);
          document.body.appendChild(form);
          form.submit();
        }
        if (button) {
          button.addEventListener('click', function () { sent = false; openPanel(); });
          window.setTimeout(function () { button.hidden = false; }, 4000);
        }
        if (window.requestAnimationFrame) window.requestAnimationFrame(openPanel);
        else openPanel();
      })();{/literal}</script>
    {elseif $autoSubmit && $token}
      <div class="bladecp-panel-access__spinner" aria-hidden="true"></div>
      <h1 class="bladecp-panel-access__title">{$panelText.preparing_title|escape:'html'}</h1>
      <p class="bladecp-panel-access__copy">{$panelText.preparing_text|escape:'html'}</p>
      <form id="bladecp-panel-access-start" method="post" action="{$panelFormUrl|escape:'html'}">
        <input type="hidden" name="token" value="{$token|escape:'html'}">
        <input type="hidden" name="serviceid" value="{$serviceId|escape:'html'}">
        <noscript><button type="submit" class="btn btn-primary bladecp-panel-access__action">{$panelText.continue|escape:'html'}</button></noscript>
      </form>
      <script>{literal}(function(){
        var form = document.getElementById('bladecp-panel-access-start');
        function submitOnce() {
          if (!form || form.getAttribute('data-submitting') === 'true') return;
          form.setAttribute('data-submitting', 'true');
          if (typeof form.requestSubmit === 'function') form.requestSubmit();
          else form.submit();
        }
        if (window.requestAnimationFrame) window.requestAnimationFrame(submitOnce);
        else submitOnce();
      })();{/literal}</script>
    {else}
      <h1 class="bladecp-panel-access__title">{$panelText.failed_title|escape:'html'}</h1>
      <p class="bladecp-panel-access__copy">{$panelText.close_tab|escape:'html'}</p>
    {/if}
  </section>
</div>
<script>{literal}(function(){
  if (window.history && window.history.replaceState) {
    window.history.replaceState(null, document.title, 'index.php?m=bladecp&action=panel-admin-access');
  }
})();{/literal}</script>
