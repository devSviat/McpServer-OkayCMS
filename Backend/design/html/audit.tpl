{$meta_title=$btr->sviat_mcp__audit_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__audit_title|escape}</div>
        </div>
    </div>
</div>

<div class="boxed">
    <p class="mcp_lead">{$btr->sviat_mcp__audit_intro|escape}</p>
    <form method="get" class="mcp_filters">
        <input type="hidden" name="controller" value="Sviat.McpServer.McpAuditAdmin">
        <div class="mcp_filter">
            <label class="heading_label" for="mcp_filter_token">{$btr->sviat_mcp__filter_token|escape}</label>
            <select class="selectpicker form-control" id="mcp_filter_token" name="token_id">
                <option value="">{$btr->sviat_mcp__filter_all|escape}</option>
                {foreach $token_options as $option}
                    <option value="{$option.id|escape}" {if $filter.token_id == $option.id}selected{/if}>{$option.name|escape}{if $option.revoked} ({$btr->sviat_mcp__revoked_suffix|escape}){/if}</option>
                {/foreach}
            </select>
        </div>
        <div class="mcp_filter">
            <label class="heading_label" for="mcp_filter_tool">{$btr->sviat_mcp__filter_tool|escape}</label>
            <select class="selectpicker form-control" id="mcp_filter_tool" name="tool">
                <option value="">{$btr->sviat_mcp__filter_all|escape}</option>
                {foreach $tool_names as $tool}
                    <option value="{$tool|escape}" {if $filter.tool == $tool}selected{/if}>{$btr->getTranslation("sviat_mcp__tool_`$tool`")|escape}</option>
                {/foreach}
            </select>
        </div>
        <div class="mcp_filter">
            <label class="heading_label" for="mcp_filter_status">{$btr->sviat_mcp__filter_status|escape}</label>
            <select class="selectpicker form-control" id="mcp_filter_status" name="status">
                <option value="">{$btr->sviat_mcp__filter_all|escape}</option>
                {foreach $statuses as $status}
                    <option value="{$status|escape}" {if $filter.status == $status}selected{/if}>{$btr->getTranslation("sviat_mcp__result_`$status`")|escape}</option>
                {/foreach}
            </select>
        </div>
        <div class="mcp_filter mcp_filter--buttons">
            <button type="submit" class="btn btn_small btn_blue"><span>{$btr->sviat_mcp__filter_apply|escape}</span></button>
            {if $filter.token_id || $filter.tool || $filter.status}
                <a class="btn btn_small btn_border-info" href="{url controller='Sviat.McpServer.McpAuditAdmin'}">{$btr->sviat_mcp__filter_reset|escape}</a>
            {/if}
        </div>
    </form>
</div>

<div class="boxed">
    <div class="mcp_h">{$btr->sviat_mcp__audit_list_title|escape}</div>
    {if $items}
        <div class="okay_list mcp_list mcp_list--audit">
            <div class="okay_list_head">
                <div class="okay_list_heading">{$btr->sviat_mcp__audit_time|escape}</div>
                <div class="okay_list_heading">{$btr->sviat_mcp__audit_token|escape}</div>
                <div class="okay_list_heading mcp_col--wide">{$btr->sviat_mcp__audit_tool|escape}</div>
                <div class="okay_list_heading">{$btr->sviat_mcp__audit_status|escape}</div>
                <div class="okay_list_heading">{$btr->sviat_mcp__audit_entity|escape}</div>
                <div class="okay_list_heading mcp_col--widest">{$btr->sviat_mcp__audit_changes|escape}</div>
            </div>
            <div class="okay_list_body">
                {foreach $items as $item}
                    <div class="okay_list_body_item">
                        <div class="okay_list_row">
                            <div class="okay_list_boding" data-label="{$btr->sviat_mcp__audit_time|escape}">{$item->created_at|escape}<div class="text_grey font_12">IP {$item->ip|escape}</div></div>
                            <div class="okay_list_boding" data-label="{$btr->sviat_mcp__audit_token|escape}">{if $item->token_name}{$item->token_name|escape}{else}#{$item->token_id|escape}{/if}</div>
                            <div class="okay_list_boding mcp_col--wide" data-label="{$btr->sviat_mcp__audit_tool|escape}">{if $item->tool_known}<div>{$btr->getTranslation("sviat_mcp__tool_`$item->tool`")|escape}</div><div class="mcp_code text_grey">{$item->tool|escape}</div>{else}<div class="mcp_code">{$item->tool|escape}</div>{/if}</div>
                            <div class="okay_list_boding" data-label="{$btr->sviat_mcp__audit_status|escape}"><span class="tag {if $item->status == 'ok'}tag-success{elseif $item->status == 'dry_run'}tag-info{elseif $item->status == 'error'}tag-danger{elseif $item->status == 'denied'}tag-warning{else}tag-default{/if}">{if in_array($item->status, $statuses)}{$btr->getTranslation("sviat_mcp__result_`$item->status`")|escape}{else}{$item->status|escape}{/if}</span></div>
                            <div class="okay_list_boding" data-label="{$btr->sviat_mcp__audit_entity|escape}">{if $item->entity_type}{if $item->entity_known}{$btr->getTranslation("sviat_mcp__entity_`$item->entity_type`")|escape}{else}{$item->entity_type|escape}{/if}{if $item->entity_id} {if $item->entity_type == 'product'}<a href="{url controller=ProductAdmin id=$item->entity_id token_id=null tool=null status=null page=null view=null}">#{$item->entity_id|escape}</a>{elseif $item->entity_type == 'category'}<a href="{url controller=CategoryAdmin id=$item->entity_id token_id=null tool=null status=null page=null view=null}">#{$item->entity_id|escape}</a>{elseif $item->entity_type == 'brand'}<a href="{url controller=BrandAdmin id=$item->entity_id token_id=null tool=null status=null page=null view=null}">#{$item->entity_id|escape}</a>{elseif $item->entity_type == 'feature'}<a href="{url controller=FeatureAdmin id=$item->entity_id token_id=null tool=null status=null page=null view=null}">#{$item->entity_id|escape}</a>{else}#{$item->entity_id|escape}{/if}{/if}{/if}</div>
                            <div class="okay_list_boding mcp_col--widest" data-label="{$btr->sviat_mcp__audit_changes|escape}">
                                {if $item->changes_pretty}
                                    <div class="mcp_toggle mcp_toggle--inline fn_toggle_wrap">
                                        {include file=$smarty.current_dir|cat:'/mcp_toggle_head.tpl' id="mcp_changes_`$item@iteration`" label=$btr->sviat_mcp__audit_show_changes open=false}
                                        <div class="toggle_body_wrap fn_card" id="mcp_changes_{$item@iteration|escape}">
                                            <pre class="mcp_pre">{$item->changes_pretty|escape}</pre>
                                        </div>
                                    </div>
                                {/if}
                                <div class="text_grey font_12">{$btr->sviat_mcp__audit_request_id|escape}: {$item->request_id|escape}</div>
                            </div>
                        </div>
                    </div>
                {/foreach}
            </div>
        </div>
        <div class="row">
            <div class="col-lg-12 col-md-12 col-sm-12 txt_center{if !$show_all} mcp_pagination--no_all{/if}">
                {include file='pagination.tpl'}
            </div>
        </div>
    {elseif $filter.token_id || $filter.tool || $filter.status}
        <div class="heading_box mt-1"><div class="text_grey">{$btr->sviat_mcp__audit_empty_filtered|escape}</div></div>
    {else}
        <div class="heading_box mt-1"><div class="text_grey">{$btr->sviat_mcp__audit_empty|escape}</div></div>
    {/if}
</div>

{if $reads}
    <div class="boxed">
        <div class="mcp_box_head">
            <div class="mcp_h">{$btr->sviat_mcp__reads_title|escape}</div>
            {if $reads_more}
                <a class="btn btn_small btn_border-info" href="{url view='reads' page=null}">{$btr->sviat_mcp__reads_show_all|escape} ({$reads_total|escape})</a>
            {/if}
        </div>
        {include file=$smarty.current_dir|cat:'/mcp_reads_list.tpl' rows=$reads}
    </div>
{/if}
