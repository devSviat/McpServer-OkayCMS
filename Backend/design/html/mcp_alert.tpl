{* Повідомлення після дії. Кожна сторінка показує лише свої коди, тож воно стоїть одразу над тим, що змінилося. *}
{if $message_success}
    <div class="alert alert--icon alert--success" role="status">
        <div class="alert__content">
            <div class="alert__title">
                {if $message_success == 'revoked'}{$btr->sviat_mcp__revoked|escape}
                {elseif $message_success == 'settings_saved'}{$btr->sviat_mcp__settings_saved|escape}
                {elseif $message_success == 'server_on'}{$btr->sviat_mcp__server_on_done|escape}
                {elseif $message_success == 'server_off'}{$btr->sviat_mcp__server_off_done|escape}
                {else}{$message_success|escape}{/if}
            </div>
        </div>
    </div>
{/if}
{if $message_error}
    <div class="alert alert--icon alert--error" role="alert">
        <div class="alert__content">
            <div class="alert__title">
                {if $message_error == 'wrong_password'}{$btr->sviat_mcp__error_wrong_password|escape}
                {elseif $message_error == 'too_many_attempts'}{$btr->sviat_mcp__error_too_many_attempts|escape}
                {elseif $message_error == 'managers_permission_required'}{$btr->sviat_mcp__error_managers_permission|escape}
                {elseif $message_error == 'manager_not_found'}{$btr->sviat_mcp__error_manager_not_found|escape}
                {elseif $message_error == 'bad_name'}{$btr->sviat_mcp__error_bad_name|escape}
                {elseif $message_error == 'scope_not_allowed'}{$btr->sviat_mcp__error_scope|escape}
                {elseif $message_error == 'bad_expiry'}{$btr->sviat_mcp__error_expiry|escape}
                {elseif $message_error == 'too_many_ips'}{$btr->sviat_mcp__error_too_many_ips|escape}
                {elseif $message_error == 'bad_ip'}{$mcp_error_text = $btr->sviat_mcp__error_bad_ip|sprintf:$error_detail}{$mcp_error_text|escape}
                {elseif $message_error == 'bad_origin'}{$mcp_error_text = $btr->sviat_mcp__error_bad_origin|sprintf:$error_detail}{$mcp_error_text|escape}
                {elseif $message_error == 'too_many_origins'}{$btr->sviat_mcp__error_too_many_origins|escape}
                {elseif $message_error == 'bad_class'}{$mcp_error_text = $btr->sviat_mcp__error_bad_class|sprintf:$error_detail}{$mcp_error_text|escape}
                {elseif $message_error == 'too_many_classes'}{$btr->sviat_mcp__error_too_many_classes|escape}
                {elseif $message_error == 'bad_rate'}{$btr->sviat_mcp__error_bad_rate|escape}
                {elseif $message_error == 'bad_input'}{$btr->sviat_mcp__error_bad_input|escape}
                {elseif $message_error == 'form_already_submitted'}{$btr->sviat_mcp__error_form_already_submitted|escape}
                {elseif $message_error == 'token_not_found'}{$btr->sviat_mcp__error_token_not_found|escape}
                {else}{$message_error|escape}{/if}
            </div>
            {if $not_saved|default:false}<p>{$btr->sviat_mcp__not_saved|escape}</p>{/if}
        </div>
    </div>
{/if}
