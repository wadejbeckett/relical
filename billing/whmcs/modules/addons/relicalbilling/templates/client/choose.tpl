{* Relical for WHMCS: the choice of domain for a Pending archiving add-on (plan D2.4, D6). Every value is plain text from Client\ClientPage and is escaped here. *}
<div class="relical-client-page">
    {if $error}<div class="alert alert-danger">{$error|escape:'html'}</div>{/if}
    <p>{$intro|escape:'html'}</p>
    {if $none}
        <p>{$none|escape:'html'}</p>
    {else}
        {foreach $domains as $domain}
            <form method="post" action="{$action|escape:'html'}" class="relical-choose">
                <input type="hidden" name="token" value="{$token|escape:'html'}">
                <input type="hidden" name="domain" value="{$domain|escape:'html'}">
                <strong>{$domain|escape:'html'}</strong>
                <button type="submit" class="btn btn-primary">{$button|escape:'html'}</button>
            </form>
        {/foreach}
    {/if}
    {if $back}<p><a href="{$back.url|escape:'html'}">{$back.label|escape:'html'}</a></p>{/if}
</div>
