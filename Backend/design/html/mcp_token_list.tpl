{* Відкликаний токен уже нічого не дозволяє: стан, строк і кнопка в цьому списку лише займали б місце. *}
<div class="okay_list mcp_list mcp_list--tokens">
    <div class="okay_list_head">
        <div class="okay_list_heading mcp_col--name">{$btr->sviat_mcp__col_name|escape}</div>
        {if !$revoked}<div class="okay_list_heading mcp_col--status">{$btr->sviat_mcp__col_status|escape}</div>{/if}
        <div class="okay_list_heading mcp_col--scopes">{$btr->sviat_mcp__col_scopes|escape}</div>
        <div class="okay_list_heading">{$btr->sviat_mcp__col_manager|escape}</div>
        {if $revoked}<div class="okay_list_heading">{$btr->sviat_mcp__col_revoked|escape}</div>{else}<div class="okay_list_heading">{$btr->sviat_mcp__col_expires|escape}</div>{/if}
        <div class="okay_list_heading mcp_col--used">{$btr->sviat_mcp__col_last_used|escape}</div>
        {if !$revoked}<div class="okay_list_heading mcp_col--action"><span class="mcp_sr">{$btr->sviat_mcp__revoke|escape}</span></div>{/if}
    </div>
    <div class="okay_list_body">
    {foreach $rows as $token}
        <div class="okay_list_body_item mcp_row--{$token->status|escape}">
            <div class="okay_list_row">
                <div class="okay_list_boding mcp_col--name"><strong>{$token->name|escape}</strong><div class="mcp_code text_grey">okmcp_{$token->hint|escape}…</div></div>
                {if !$revoked}<div class="okay_list_boding mcp_col--status" data-label="{$btr->sviat_mcp__col_status|escape}"><span class="tag {if $token->status == 'active'}tag-success{else}tag-warning{/if}">{if $token->status == 'active'}{$btr->sviat_mcp__status_active|escape}{else}{$btr->sviat_mcp__status_expired|escape}{/if}</span></div>{/if}
                <div class="okay_list_boding mcp_col--scopes" data-label="{$btr->sviat_mcp__col_scopes|escape}">
                    {foreach $token->scopes as $scope}
                        <span class="tag {if ($scope.code == 'catalog:publish' || $scope.code == 'blog:publish') && !$revoked}tag-warning{else}tag-default{/if}" title="{$scope.code|escape}">{if $scope.key}{$btr->getTranslation("sviat_mcp__scope_`$scope.key`")|escape}{else}{$scope.code|escape}{/if}</span>
                    {/foreach}
                </div>
                <div class="okay_list_boding" data-label="{$btr->sviat_mcp__col_manager|escape}">{$token->manager_login|escape}</div>
                {if $revoked}<div class="okay_list_boding" data-label="{$btr->sviat_mcp__col_revoked|escape}">{$token->revoked_at|escape}</div>{/if}
            {if !$revoked}<div class="okay_list_boding" data-label="{$btr->sviat_mcp__col_expires|escape}">{if $token->expires_at}{$token->expires_at|escape}{else}<span class="text_attention">{$btr->sviat_mcp__never|escape}</span>{/if}</div>{/if}
                <div class="okay_list_boding mcp_col--used" data-label="{$btr->sviat_mcp__col_last_used|escape}">{if $token->last_used_at}{$token->last_used_at|escape}<div class="text_grey font_12">IP {$token->last_used_ip|escape}</div>{else}<span class="text_grey">{$btr->sviat_mcp__not_used|escape}</span>{/if}</div>
                {if !$revoked}
                    <div class="okay_list_boding mcp_col--action">
                        <form method="post">
                            <input type="hidden" name="session_id" value="{$smarty.session.id|escape}">
                            <input type="hidden" name="action" value="revoke">
                            <input type="hidden" name="token_id" value="{$token->id|escape}">
                            <button type="submit" class="btn btn_small btn_border-info" data-mcp-confirm="{$btr->sviat_mcp__revoke_confirm|escape}">
                                <span>{$btr->sviat_mcp__revoke|escape}</span>
                            </button>
                        </form>
                    </div>
                {/if}
            </div>
        </div>
    {/foreach}
    </div>
</div>
