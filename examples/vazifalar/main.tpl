{* Vazifalar — phpn ilovasi (desktop, Android).  phpn run main.tpl *}
{app title="Vazifalar" theme=mavzu() width=420 height=760}
    {provide VazifaStore}

    {route "/"            page=Bosh}
    {route "/vazifa/{id}" page=Tafsilot}
    {route "/sozlamalar"  page=Sozlamalar}
{/app}
