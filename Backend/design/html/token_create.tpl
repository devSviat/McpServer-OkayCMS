{$meta_title=$btr->sviat_mcp__create_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__create_title|escape}</div>
            <div class="box_btn_heading">
                <a class="btn btn_small btn_border-info" href="{url controller='Sviat.McpServer.McpTokensAdmin' view=null}">{$btr->sviat_mcp__back_to_list|escape}</a>
            </div>
        </div>
    </div>
</div>

{include file=$smarty.current_dir|cat:'/mcp_alert.tpl'}

<form method="post" autocomplete="off">
    <input type="hidden" name="session_id" value="{$smarty.session.id|escape}">
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="nonce" value="{$create_nonce|escape}">
    <div class="boxed">
        <div class="mcp_form">
            <p class="mcp_lead">{$btr->sviat_mcp__intro_token|escape}</p>

            <div class="mcp_field">
                <label class="heading_label" for="mcp_name">{$btr->sviat_mcp__field_name|escape}</label>
                <input class="form-control" id="mcp_name" name="name" type="text" maxlength="100" required value="{$form.name|escape}" placeholder="{$btr->sviat_mcp__name_placeholder|escape}" aria-describedby="mcp_name_hint">
                <p class="mcp_hint" id="mcp_name_hint">{$btr->sviat_mcp__name_hint|escape}</p>
            </div>

            {if $may_pick_manager}
                <div class="mcp_field">
                    <label class="heading_label" for="mcp_manager">{$btr->sviat_mcp__field_manager|escape}</label>
                    <select id="mcp_manager" name="manager_id" class="selectpicker form-control" aria-describedby="mcp_manager_hint">
                        {foreach $manager_options as $option}
                            <option value="{$option->id|escape}" {if $option->id == $form.manager_id}selected{/if}>{$option->login|escape}</option>
                        {/foreach}
                    </select>
                    <p class="mcp_hint" id="mcp_manager_hint">{$btr->sviat_mcp__manager_hint|escape}</p>
                </div>
            {/if}

            <fieldset class="mcp_field">
                <legend class="heading_label">{$btr->sviat_mcp__field_scopes|escape}</legend>
                <p class="mcp_hint">{$btr->sviat_mcp__scopes_hint|escape}</p>
                {foreach $scope_options as $scope}
                    <div class="mcp_check">
                        <input class="hidden_check" type="checkbox" id="mcp_scope_{$scope@iteration|escape}" name="scopes[]" value="{$scope.code|escape}" {if in_array($scope.code, $form.scopes)}checked{/if}>
                        <label class="okay_ckeckbox" for="mcp_scope_{$scope@iteration|escape}">
                            <span class="mcp_check_text">
                                {if $scope.key}
                                    <span class="mcp_option_title">{$btr->getTranslation("sviat_mcp__scope_`$scope.key`")|escape}</span>
                                    <span class="mcp_hint">{$btr->getTranslation("sviat_mcp__scope_`$scope.key`_hint")|escape}</span>
                                    {if $scope.code == 'catalog:publish'}<span class="mcp_hint text_attention">{$btr->sviat_mcp__scope_catalog_publish_warning|escape}</span>{/if}
                                    {if $scope.code == 'blog:publish'}<span class="mcp_hint text_attention">{$btr->sviat_mcp__scope_blog_publish_warning|escape}</span>{/if}
                                {else}
                                    <span class="mcp_option_title">{$scope.code|escape}</span>
                                {/if}
                            </span>
                        </label>
                    </div>
                {/foreach}
            </fieldset>

            <div class="mcp_field">
                <label class="heading_label" for="mcp_expiry">{$btr->sviat_mcp__field_expiry|escape}</label>
                <select id="mcp_expiry" name="expiry" class="selectpicker form-control fn_mcp_expiry mcp_narrow" aria-describedby="mcp_expiry_hint">
                    {foreach $expiry_options as $option}
                        <option value="{$option|escape}" {if $option == $form.expiry}selected{/if}>{$btr->getTranslation("sviat_mcp__expiry_`$option`")|escape}</option>
                    {/foreach}
                </select>
                <p class="mcp_hint" id="mcp_expiry_hint">{$btr->sviat_mcp__expiry_hint|escape}</p>
                <div class="alert alert--icon alert--warning mcp_alert fn_mcp_never_warning" role="status" {if $form.expiry != 'never'}hidden{/if}>
                    <div class="alert__content">{$btr->sviat_mcp__expiry_never_warning|escape}</div>
                </div>
            </div>

            {$mcp_open = $form.ip_allowlist || $message_error == 'bad_ip' || $message_error == 'too_many_ips'}
            <div class="mcp_toggle fn_toggle_wrap">
                {include file=$smarty.current_dir|cat:'/mcp_toggle_head.tpl' id='mcp_create_more' label=$btr->sviat_mcp__advanced open=$mcp_open}
                <div class="toggle_body_wrap fn_card{if $mcp_open} on{/if}" id="mcp_create_more">
                    <div class="mcp_field">
                        <label class="heading_label" for="mcp_ip">{$btr->sviat_mcp__field_ip|escape}</label>
                        <textarea class="form-control" id="mcp_ip" name="ip_allowlist" rows="3" aria-describedby="mcp_ip_hint">{$form.ip_allowlist|escape}</textarea>
                        <p class="mcp_hint" id="mcp_ip_hint">{$btr->sviat_mcp__ip_hint|escape}</p>
                    </div>
                </div>
            </div>

            <div class="mcp_field">
                <label class="heading_label" for="mcp_password">{$btr->sviat_mcp__field_password|escape}</label>
                <input class="form-control mcp_narrow" id="mcp_password" name="password" type="password" autocomplete="current-password" required value="" aria-describedby="mcp_password_hint">
                <p class="mcp_hint" id="mcp_password_hint">{$btr->sviat_mcp__password_hint|escape}</p>
            </div>

            <button type="submit" class="btn btn_small btn_blue">
                {include file='svg_icon.tpl' svgId='plus'}
                <span>{$btr->sviat_mcp__create|escape}</span>
            </button>
        </div>
    </div>
</form>
