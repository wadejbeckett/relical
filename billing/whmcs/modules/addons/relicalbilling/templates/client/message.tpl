{* Relical for WHMCS: the client page's answer (plan D6). Every value is plain text from Client\ClientPage and is escaped here. *}
<div class="relical-client-page">
    <p>{$message|escape:'html'}</p>
    {if $link}<p><a class="btn btn-primary" href="{$link.url|escape:'html'}">{$link.label|escape:'html'}</a></p>{/if}
    {if $back}<p><a href="{$back.url|escape:'html'}">{$back.label|escape:'html'}</a></p>{/if}
</div>
