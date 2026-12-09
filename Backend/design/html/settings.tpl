{$meta_title=$btr->sviat_mcp__settings_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__settings_title|escape}</div>
            <div class="box_btn_heading">
                <a class="btn btn_small btn_border-info" href="{url controller='Sviat.McpServer.McpTokensAdmin' view=null}">{$btr->sviat_mcp__back_to_list|escape}</a>
            </div>
        </div>
    </div>
</div>

{include file=$smarty.current_dir|cat:'/mcp_alert.tpl' not_saved=true}

{if $http_blocked}
    <div class="alert alert--icon alert--warning" role="status">
        <div class="alert__content">{$btr->sviat_mcp__http_blocked|escape}</div>
    </div>
{/if}

<form method="post">
    <input type="hidden" name="session_id" value="{$smarty.session.id|escape}">
    <input type="hidden" name="action" value="settings">
    <div class="boxed">
        <div class="mcp_form">
            <div class="mcp_field">
                <label class="heading_label" for="mcp_rate_token">{$btr->sviat_mcp__setting_rate_token|escape}</label>
                <div class="mcp_unit">
                    <input class="form-control" id="mcp_rate_token" name="rate_per_token" type="number" min="1" max="10000" value="{$form.rate_per_token|escape}" aria-describedby="mcp_rate_token_hint">
                    <span>{$btr->sviat_mcp__per_minute|escape}</span>
                </div>
                <p class="mcp_hint" id="mcp_rate_token_hint">{$btr->sviat_mcp__setting_rate_token_hint|escape}</p>
            </div>

            <div class="mcp_field">
                <label class="heading_label" for="mcp_classes">{$btr->sviat_mcp__setting_classes|escape}</label>
                <textarea class="form-control" id="mcp_classes" name="allowed_classes" rows="2" aria-describedby="mcp_classes_hint">{$form.allowed_classes|escape}</textarea>
                <p class="mcp_hint" id="mcp_classes_hint">{$btr->sviat_mcp__setting_classes_hint|escape}</p>
            </div>

            {$mcp_open = $form.allowed_origins || $form.allow_http || $message_error}
            <div class="mcp_toggle fn_toggle_wrap">
                {include file=$smarty.current_dir|cat:'/mcp_toggle_head.tpl' id='mcp_settings_more' label=$btr->sviat_mcp__settings_advanced open=$mcp_open}
                <div class="toggle_body_wrap fn_card{if $mcp_open} on{/if}" id="mcp_settings_more">
                    <div class="mcp_field">
                        <label class="heading_label" for="mcp_origins">{$btr->sviat_mcp__setting_origins|escape}</label>
                        <textarea class="form-control" id="mcp_origins" name="allowed_origins" rows="3" aria-describedby="mcp_origins_hint">{$form.allowed_origins|escape}</textarea>
                        <p class="mcp_hint" id="mcp_origins_hint">{$btr->sviat_mcp__setting_origins_hint|escape}</p>
                    </div>
                    <div class="mcp_field">
                        <label class="heading_label" for="mcp_rate_failed">{$btr->sviat_mcp__setting_rate_failed|escape}</label>
                        <div class="mcp_unit">
                            <input class="form-control" id="mcp_rate_failed" name="rate_failed_per_ip" type="number" min="1" max="10000" value="{$form.rate_failed_per_ip|escape}" aria-describedby="mcp_rate_failed_hint">
                            <span>{$btr->sviat_mcp__per_minute|escape}</span>
                        </div>
                        <p class="mcp_hint" id="mcp_rate_failed_hint">{$btr->sviat_mcp__setting_rate_failed_hint|escape}</p>
                    </div>
                    <div class="mcp_field">
                        <div class="mcp_check">
                            <input class="hidden_check" type="checkbox" id="mcp_allow_http" name="allow_http" value="1" {if $form.allow_http}checked{/if}>
                            <label class="okay_ckeckbox" for="mcp_allow_http">
                                <span class="mcp_check_text">
                                    <span class="mcp_option_title">{$btr->sviat_mcp__setting_allow_http|escape}</span>
                                    <span class="mcp_hint text_attention">{$btr->sviat_mcp__setting_allow_http_warning|escape}</span>
                                </span>
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn_small btn_blue">
                {include file='svg_icon.tpl' svgId='checked'}
                <span>{$btr->sviat_mcp__settings_save|escape}</span>
            </button>
        </div>
    </div>
</form>
