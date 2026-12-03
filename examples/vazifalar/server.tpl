{* Vazifalar API + veb sahifa.  phpn run server.tpl  ->  http://localhost:8080 *}
{server port=8080 db="vazifalar.db"}
    {middleware Cors}

    {group "/api"}
        {get    "/vazifalar"      do=VazifaApi::royxat}
        {post   "/vazifalar"      do=VazifaApi::qosh}
        {get    "/vazifalar/{id}" do=VazifaApi::bitta}
        {patch  "/vazifalar/{id}" do=VazifaApi::almashtir}
        {delete "/vazifalar/{id}" do=VazifaApi::ochir}
    {/group}

    {ws "/jonli"}

    {get "/" page=web/Bosh with=VazifaApi::sahifa}
{/server}
