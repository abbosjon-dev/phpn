{server port=8080 db="sqlite::memory:" log=false}
    {middleware Cors}
    {group "/api"}
        {get    "/kitoblar"      do=KitobApi::royxat}
        {post   "/kitoblar"      do=KitobApi::qosh}
        {get    "/kitoblar/{id}" do=KitobApi::bitta}
        {patch  "/kitoblar/{id}" do=KitobApi::oqildi}
        {delete "/kitoblar/{id}" do=KitobApi::ochir}
    {/group}
    {group "/admin" middleware=Kalit}
        {get "/statistika" do=KitobApi::statistika}
    {/group}
    {get "/" page=web/Bosh with=KitobApi::sahifa}
{/server}
