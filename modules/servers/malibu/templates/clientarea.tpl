{if $error}
  <div class="alert alert-danger">{$error|escape:'html'}</div>
{else}
  {if $actionError}
    <div class="alert alert-danger">{$actionError|escape:'html'}</div>
  {/if}
  {if $actionSuccess}
    <div class="alert alert-success">{$actionSuccess|escape:'html'}</div>
  {/if}

  <div class="panel panel-default">
    <div class="panel-heading"><strong>API Key &amp; Usage</strong></div>
    <div class="panel-body">
      <div class="row">
        <div class="col-sm-3"><strong>Status</strong><br><span>{$keyStatus|escape:'html'}</span></div>
        <div class="col-sm-3"><strong>Budget</strong><br><span>${$budgetUsd|escape:'html'}</span></div>
        <div class="col-sm-3"><strong>Spent</strong><br><span>${$spentUsd|escape:'html'}</span></div>
        <div class="col-sm-3"><strong>Remaining</strong><br><span>${$remainingUsd|escape:'html'}</span></div>
      </div>

      <hr>

      <p><strong>Key ID:</strong> <code>{$keyId|escape:'html'}</code></p>
      <p><strong>Base URL:</strong> <code>{$baseUrl|escape:'html'}</code></p>

      {if $apiKey}
        <p><strong>API Key:</strong></p>
        <div class="input-group">
          <input id="malibu-api-key" type="password" class="form-control" value="{$apiKey|escape:'html'}" readonly>
          <span class="input-group-btn">
            <button type="button" class="btn btn-default" onclick="var i=document.getElementById('malibu-api-key');i.type=i.type==='password'?'text':'password';">Show / Hide</button>
            <button type="button" class="btn btn-default" onclick="navigator.clipboard.writeText(document.getElementById('malibu-api-key').value);">Copy</button>
          </span>
        </div>
      {else}
        <p class="text-muted">Rotate your key to generate a new secret.</p>
      {/if}

      <hr>

      <form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceId|escape:'url'}" onsubmit="return confirm('Rotate this API key? Your previous key will stop working immediately.');">
        <input type="hidden" name="token" value="{$csrfToken|escape:'html'}">
        <input type="hidden" name="malibu_action" value="rotate">
        <button type="submit" class="btn btn-warning">Rotate API Key</button>
      </form>
    </div>
  </div>

  <div class="panel panel-default">
    <div class="panel-heading"><strong>Quick Setup</strong></div>
    <div class="panel-body">
      <p><strong>cURL</strong></p>
      <pre>curl {$baseUrl|escape:'html'}/v1/chat/completions \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"model":"deepseek/deepseek-v4.1-flash","messages":[{"role":"user","content":"Hello"}]}'</pre>

      <p><strong>OpenAI Python SDK</strong></p>
      <pre>from openai import OpenAI

client = OpenAI(base_url="{$baseUrl|escape:'html'}/v1", api_key="YOUR_API_KEY")
resp = client.chat.completions.create(
    model="deepseek/deepseek-v4.1-flash",
    messages=[{"role": "user", "content": "Hello"}],
)
print(resp.choices[0].message.content)</pre>
    </div>
  </div>
{/if}
