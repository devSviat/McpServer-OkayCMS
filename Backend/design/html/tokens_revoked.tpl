{$meta_title=$btr->sviat_mcp__revoked_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__revoked_title|escape}{if $revoked_count} ({$revoked_count|escape}){/if}</div>
            <div class="box_btn_heading">
                <a class="btn btn_small btn_border-info" href="{url controller='Sviat.McpServer.McpTokensAdmin' view=null page=null}">{$btr->sviat_mcp__back_to_list|escape}</a>
            </div>
        </div>
    </div>
</div>

<div class="boxed">
    {if $tokens}
        {include file=$smarty.current_dir|cat:'/mcp_token_list.tpl' rows=$tokens revoked=true}
        <div class="row">
            <div class="col-lg-12 col-md-12 col-sm-12 txt_center">
                {include file='pagination.tpl'}
            </div>
        </div>
    {else}
        <div class="heading_box mt-1"><div class="text_grey">{$btr->sviat_mcp__revoked_empty|escape}</div></div>
    {/if}
</div>
