{* Relical for WHMCS: the domains of a service that can be archived, with the price (plan D2.3, D6). Every value is plain text from Client\ClientPage and is escaped here. *}
<div class="relical-client-page">
    {if $error}<div class="alert alert-danger">{$error|escape:'html'}</div>{/if}
    <p>{$intro|escape:'html'}</p>
    {if $price}<p>{$price|escape:'html'}</p>{/if}
    {if $none}
        <p>{$none|escape:'html'}</p>
    {else}
        {foreach $domains as $domain}
            <form method="post" action="{$action|escape:'html'}" class="relical-order">
                <input type="hidden" name="token" value="{$token|escape:'html'}">
                <input type="hidden" name="domain" value="{$domain|escape:'html'}">
                <strong>{$domain|escape:'html'}</strong>
                {if $terms}
                    <label><input type="checkbox" name="accepttos" value="1"> <a href="{$terms.url|escape:'html'}" target="_blank" rel="noopener">{$terms.label|escape:'html'}</a></label>
                {/if}
                <button type="submit" class="btn btn-primary">{$button|escape:'html'}</button>
            </form>
        {/foreach}
    {/if}
    {if $back}<p><a href="{$back.url|escape:'html'}">{$back.label|escape:'html'}</a></p>{/if}
</div>
