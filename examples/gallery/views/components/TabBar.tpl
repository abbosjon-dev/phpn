{use GalleryStore as $store}

{* route tabs: every tab has its own page stack and keeps its scroll position *}
{bottom_nav}
    {nav_item text=t('tab.basics') icon=home to="/"}
    {nav_item text=t('tab.inputs') icon=edit to="/inputs"}
    {nav_item text=t('tab.overlays') icon=grid to="/overlays"}
    {nav_item text=t('tab.lists') icon=list to="/lists" badge=$store->favorites()}
{/bottom_nav}
