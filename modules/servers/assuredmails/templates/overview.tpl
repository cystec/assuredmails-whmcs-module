{*
  AssuredMails — shown beneath WHMCS's own product overview.

  Deliberately no webmail link and no mail-client settings here: both differ
  by mail server and are already in the panel, which is the one place they are
  kept right. A second copy here would go stale the first time an account
  moved.
*}
<div class="card mb-4">
    <div class="card-body">
        <h3 class="card-title">Your email</h3>

        {if $assuredmailsUsername}
            <p class="mb-2">
                Sign-in name: <strong>{$assuredmailsUsername|escape:'html'}</strong>
                <br>
                <span class="text-muted">Use the password for this service.</span>
            </p>
        {/if}

        {if $assuredmailsDomain}
            <p class="mb-3">
                To start using email on <strong>{$assuredmailsDomain|escape:'html'}</strong>,
                open the panel and publish the DNS records it shows you. Email cannot be added
                to the domain until those records are in place.
            </p>
        {/if}

        {if $assuredmailsServiceId && $assuredmailsUsername}
            {if $assuredmailsActive}
                {* WHMCS checks the signed-in client owns this service, then asks the
                   module for a single-use link and sends the customer to it. Only
                   for an Active service; the module refuses the link otherwise. *}
                <a href="{$WEB_ROOT}/clientarea.php?action=productdetails&amp;id={$assuredmailsServiceId}&amp;dosinglesignon=1"
                   class="btn btn-primary" target="_blank" rel="noopener">
                    Manage email
                </a>
            {else}
                <p class="text-muted mb-0">{$assuredmailsInactive|escape:'html'}</p>
            {/if}
        {/if}
    </div>
</div>
