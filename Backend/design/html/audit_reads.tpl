{$meta_title=$btr->sviat_mcp__reads_title scope=global}

<div class="row">
    <div class="col-lg-12 col-md-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">{$btr->sviat_mcp__reads_title|escape}{if $total} - {$total|escape}{/if}</div>
            <div class="box_btn_heading">
                <a class="btn btn_small btn_border-info" href="{url view=null page=null}">{$btr->sviat_mcp__reads_back|escape}</a>
            </div>
        </div>
    </div>
</div>

<div class="boxed">
    {if $reads}
        {include file=$smarty.current_dir|cat:'/mcp_reads_list.tpl' rows=$reads}
        <div class="row">
            <div class="col-lg-12 col-md-12 col-sm-12 txt_center{if !$show_all} mcp_pagination--no_all{/if}">
                {include file='pagination.tpl'}
            </div>
        </div>
    {else}
        <div class="heading_box mt-1"><div class="text_grey">{$btr->sviat_mcp__reads_empty|escape}</div></div>
    {/if}
</div>
