{$meta_title=$btr->sviat_mcp__created_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__created_title|escape}</div>
        </div>
    </div>
</div>

<div class="alert alert--icon alert--warning" role="alert">
    <div class="alert__content">
        <div class="alert__title">{$btr->sviat_mcp__created_warning|escape}</div>
    </div>
</div>

<div class="boxed">
    <div class="heading_box">{$btr->sviat_mcp__your_token|escape}: {$created_name|escape}</div>
    <div class="mcp_token_row">
        <input id="mcp_token_value" class="form-control mcp_token" type="text" readonly autocomplete="off" spellcheck="false" aria-label="{$btr->sviat_mcp__your_token|escape}" value="{$created_token|escape}">
        <button type="button" class="btn btn_blue fn_mcp_copy mcp_copy" data-target="#mcp_token_value" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
    </div>
    {if !$server_enabled}
        <div class="alert alert--icon alert--warning mcp_alert" role="status">
            <div class="alert__content">{$btr->sviat_mcp__server_off_created|escape}</div>
        </div>
    {/if}
    {if $http_blocked}
        <div class="alert alert--icon alert--warning mcp_alert" role="status">
            <div class="alert__content">{$btr->sviat_mcp__http_blocked|escape}</div>
        </div>
    {/if}
</div>

<div class="boxed">
    <div class="heading_box">{$btr->sviat_mcp__connect_title|escape}</div>
    <ol class="mcp_guide">
        <li>
            <h3 class="mcp_h">{$btr->sviat_mcp__connect_step_env|escape}</h3>
            <p class="mcp_hint">{$btr->sviat_mcp__env_text|escape}</p>

            <div class="heading_label mcp_label">{$btr->sviat_mcp__env_macos|escape}</div>
            <p class="mcp_hint">{$btr->sviat_mcp__env_macos_open|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_open_macos" class="mcp_command">touch ~/.zshrc &amp;&amp; open -e ~/.zshrc</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_open_macos" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>
            <p class="mcp_hint">{$btr->sviat_mcp__env_macos_paste|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_env_macos" class="mcp_command">export OKAY_MCP_TOKEN='&lt;{$btr->sviat_mcp__env_placeholder|escape}&gt;'</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_token_value" data-mcp-format="export OKAY_MCP_TOKEN='%s'" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>

            <div class="heading_label mcp_label">{$btr->sviat_mcp__env_linux|escape}</div>
            <p class="mcp_hint">{$btr->sviat_mcp__env_linux_open|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_open_linux" class="mcp_command">nano ~/.zshrc</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_open_linux" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>
            <p class="mcp_hint">{$btr->sviat_mcp__env_linux_paste|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_env_linux" class="mcp_command">export OKAY_MCP_TOKEN='&lt;{$btr->sviat_mcp__env_placeholder|escape}&gt;'</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_token_value" data-mcp-format="export OKAY_MCP_TOKEN='%s'" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>

            <div class="heading_label mcp_label">{$btr->sviat_mcp__env_windows|escape}</div>
            <p class="mcp_hint">{$btr->sviat_mcp__env_windows_hint|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_env_windows" class="mcp_command">setx OKAY_MCP_TOKEN "&lt;{$btr->sviat_mcp__env_placeholder|escape}&gt;"</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_token_value" data-mcp-format="setx OKAY_MCP_TOKEN &quot;%s&quot;" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>
            <p class="mcp_hint">{$btr->sviat_mcp__env_check|escape}</p>
            <p class="mcp_hint">{$btr->sviat_mcp__env_safer_hint|escape}</p>
        </li>
        <li>
            <h3 class="mcp_h">{$btr->sviat_mcp__connect_step_client|escape}</h3>

            <div class="heading_label mcp_label">Claude Code</div>
            <p class="mcp_hint">{$btr->sviat_mcp__claude_text|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_command_claude" class="mcp_command">{$command_claude|escape}</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_command_claude" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>

            <div class="heading_label mcp_label">Codex</div>
            <p class="mcp_hint">{$btr->sviat_mcp__codex_text|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_command_codex" class="mcp_command">{$command_codex|escape}</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_command_codex" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>
        </li>
        <li>
            <h3 class="mcp_h">{$btr->sviat_mcp__connect_step_check|escape}</h3>
            <p class="mcp_hint">{$btr->sviat_mcp__check_list_text|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_command_check" class="mcp_command">claude mcp list</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_command_check" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>
            <p class="mcp_hint">{$btr->sviat_mcp__check_codex_text|escape}</p>
            <div class="mcp_command_row">
                <code id="mcp_command_check_codex" class="mcp_command">codex mcp list</code>
                <button type="button" class="btn btn_small btn_border-info fn_mcp_copy mcp_copy" data-target="#mcp_command_check_codex" data-copied="{$btr->sviat_mcp__copied|escape}">{$btr->sviat_mcp__copy|escape}</button>
            </div>
            <p class="mcp_hint">{$btr->sviat_mcp__check_text|escape}</p>
        </li>
    </ol>
</div>

<a class="btn btn_small btn_blue" href="{url controller='Sviat.McpServer.McpTokensAdmin' view=null}">{$btr->sviat_mcp__back|escape}</a>
