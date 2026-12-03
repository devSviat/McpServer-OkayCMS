<div class="okay_list mcp_list mcp_list--reads">
    <div class="okay_list_head">
        <div class="okay_list_heading">{$btr->sviat_mcp__reads_day|escape}</div>
        <div class="okay_list_heading">{$btr->sviat_mcp__audit_token|escape}</div>
        <div class="okay_list_heading mcp_col--wide">{$btr->sviat_mcp__audit_tool|escape}</div>
        <div class="okay_list_heading">{$btr->sviat_mcp__reads_calls|escape}</div>
        <div class="okay_list_heading">{$btr->sviat_mcp__reads_period|escape}</div>
    </div>
    <div class="okay_list_body">
        {foreach $rows as $read}
            <div class="okay_list_body_item">
                <div class="okay_list_row">
                    <div class="okay_list_boding" data-label="{$btr->sviat_mcp__reads_day|escape}">{$read->day|escape}</div>
                    <div class="okay_list_boding" data-label="{$btr->sviat_mcp__audit_token|escape}">{if $read->token_name}{$read->token_name|escape}{else}#{$read->token_id|escape}{/if}</div>
                    <div class="okay_list_boding mcp_col--wide" data-label="{$btr->sviat_mcp__audit_tool|escape}">{if $read->tool_known}<div>{$btr->getTranslation("sviat_mcp__tool_`$read->tool`")|escape}</div><div class="mcp_code text_grey">{$read->tool|escape}</div>{else}<div class="mcp_code">{$read->tool|escape}</div>{/if}</div>
                    <div class="okay_list_boding" data-label="{$btr->sviat_mcp__reads_calls|escape}">{$read->hits|escape}</div>
                    <div class="okay_list_boding" data-label="{$btr->sviat_mcp__reads_period|escape}">{$read->period|escape}</div>
                </div>
            </div>
        {/foreach}
    </div>
</div>
