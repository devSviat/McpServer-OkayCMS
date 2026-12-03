{* Згортання робить обробник .fn_toggle_card з index.tpl ядра (є на стоку й форку): крутить .fn_icon_arrow
   і робить slideToggle для .fn_card у найближчому .fn_toggle_wrap. Згорнутий розділ показує шеврон униз, як «Детальніше»
   у списку модулів. Шеврон вбудовано, бо в svg_icon.tpl стоку chevron_down немає (там іконковий шрифт). *}
<button type="button" class="mcp_toggle_head fn_toggle_card" aria-expanded="{if $open}true{else}false{/if}" aria-controls="{$id|escape}">
    <span>{$label|escape}</span>
    <span class="fn_icon_arrow mcp_toggle_arrow{if $open} rotate_180{/if}" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6l6 -6"/></svg></span>
</button>
