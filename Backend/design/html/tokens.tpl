{$meta_title=$btr->sviat_mcp__tokens_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__tokens_title|escape}</div>
            <div class="box_btn_heading">
                <a class="btn btn_small btn-info" href="{url controller='Sviat.McpServer.McpTokensAdmin' view='create'}">
                    {include file='svg_icon.tpl' svgId='plus'}
                    <span>{$btr->sviat_mcp__create|escape}</span>
                </a>
            </div>
        </div>
    </div>
</div>

{include file=$smarty.current_dir|cat:'/mcp_alert.tpl'}

<div class="boxed mcp_server">
    <div class="mcp_server_text">
        <div class="mcp_server_state">
            <span class="mcp_dot {if $server_enabled}mcp_dot--on{/if}" aria-hidden="true"></span>
            {if $server_enabled}{$btr->sviat_mcp__server_state_on|escape}{else}{$btr->sviat_mcp__server_state_off|escape}{/if}
        </div>
        {if $server_enabled}
            <div class="mcp_hint">{$btr->sviat_mcp__endpoint|escape}: <span class="mcp_code">{$endpoint_url|escape}</span></div>
        {else}
            <div class="mcp_hint">{$btr->sviat_mcp__server_off|escape}</div>
        {/if}
    </div>
    <div class="mcp_server_actions">
        <form method="post">
            <input type="hidden" name="session_id" value="{$smarty.session.id|escape}">
            <input type="hidden" name="action" value="server">
            {if $server_enabled}
                <button type="submit" class="btn btn_small btn_border-info" data-mcp-confirm="{$btr->sviat_mcp__server_off_confirm|escape}">{$btr->sviat_mcp__server_turn_off|escape}</button>
            {else}
                <input type="hidden" name="enabled" value="1">
                <button type="submit" class="btn btn_small btn_blue">{$btr->sviat_mcp__server_turn_on|escape}</button>
            {/if}
        </form>
        <a class="btn btn_small btn_border-info" href="{url controller='Sviat.McpServer.McpTokensAdmin' view='settings'}">{$btr->sviat_mcp__settings_title|escape}</a>
    </div>
</div>

<div class="boxed">
    {if $tokens}
        {include file=$smarty.current_dir|cat:'/mcp_token_list.tpl' rows=$tokens revoked=false}
    {else}
        <div class="mcp_intro">
            <p class="mcp_lead">{if $revoked_count}{$btr->sviat_mcp__no_active_tokens|escape}{else}{$btr->sviat_mcp__no_tokens|escape}{/if}</p>
            <p>{$btr->sviat_mcp__intro_text|escape}</p>
            <ol class="mcp_steps">
                {if !$server_enabled}
                    <li>{$btr->sviat_mcp__step_server_on|escape}</li>
                {/if}
                <li><a href="{url controller='Sviat.McpServer.McpTokensAdmin' view='create'}">{$btr->sviat_mcp__step_create|escape}</a></li>
                <li>{$btr->sviat_mcp__step_copy|escape}</li>
            </ol>
        </div>
    {/if}
    {if $revoked_count}
        {$mcp_text = $btr->sviat_mcp__revoked_list|sprintf:$revoked_count}
        <p class="mcp_revoked_link"><a href="{url controller='Sviat.McpServer.McpTokensAdmin' view='revoked'}">{$mcp_text|escape}</a></p>
    {/if}
</div>
