<?php

// The admin submodule only distributes built assets. These replacements target
// its pinned a260c84d build; other builds must be reviewed before patching.
function replaceAdminFragment(string $source, string $before, string $after): string
{
    $result = str_replace($before, $after, $source, $count);
    if ($count !== 1) {
        throw new RuntimeException('Admin patch expected one occurrence: ' . substr($before, 0, 100));
    }
    return $result;
}

try {
    $root = dirname(__DIR__);
    $admin = $root . '/public/assets/admin';
    $originalFile = 'assets/index-CEIYH7i8.js';
    $upstreamHash = 'f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77';
    $bundle = file_get_contents($admin . '/' . $originalFile);
    if (hash('sha256', $bundle) !== $upstreamHash) {
        throw new RuntimeException('Unsupported admin bundle. Review the upstream changes before updating this patch.');
    }

    $start = strpos($bundle, 'function $$t(){');
    $end = $start === false ? false : strpos($bundle, 'function q$t(', $start);
    if ($start === false || $end === false) {
        throw new RuntimeException('Usage overview component not found.');
    }
    $overview = substr($bundle, $start, $end - $start);
    foreach ([
        // Keep calendar dates throughout this card. LS/ES can use different
        // browser UTC offsets on a DST boundary and shift the selected day.
        ['const n=ES(new Date);', 'const n=XboardUsageToday();'],
        ['return{startDate:LS(e),endDate:LS(n)}', 'return{startDate:e,endDate:n}'],
        ['return{startDate:LS(i),endDate:LS(n)}', 'return{startDate:i,endDate:n}'],
        ['c=e=>_S(ES(e),"yyyy-MM-dd")', 'c=e=>_S(e,"yyyy-MM-dd")'],
        ['H.useState("amount")', 'H.useState("users")'],
        ['{data:d}=pC', '{data:d,isLoading:usageLoading,isError:usageError,refetch:retryUsage}=pC'],
        ['queryKey:["orderStat"', 'queryKey:["usageStat"'],
        ['await AL({start_date:c(a),end_date:c(l)})', 'await IL(ML+"/stat/getUsage",{params:{start_date:c(a),end_date:c(l)}})'],
        // Upstream polls this card every 30s because its order totals change
        // during the day and cost one row per day. These daily aggregates scan
        // users x rates x days twice per request, so drop the timer and refetch
        // on mount, on a range change, or on focus once the data is stale.
        ['refetchInterval:3e4', 'staleTime:3e5'],
        ['o("dashboard:overview.title")', 'o("dashboard:usage.title")'],
        ['value:"amount",children:o("dashboard:overview.amount")', 'value:"users",children:o("dashboard:usage.users")'],
        ['value:"count",children:o("dashboard:overview.count")', 'value:"traffic",children:o("dashboard:usage.traffic")'],
        ['U$t.map(e=>Q.jsx(', 'U$t.filter(e=>["7d","30d","custom"].includes(e.value)).map(e=>Q.jsx('],
        // available_from is already a calendar date; bounds use the same
        // application calendar day as the preset ranges.
        ['captionLayout:"dropdown",numberOfMonths:2', 'captionLayout:"dropdown",numberOfMonths:2,disabled:[{before:d?.summary?.available_from?new Date(d.summary.available_from+"T00:00:00"):bS(XboardUsageToday(),29)},{after:XboardUsageToday()}]'],
        ['className:"flex items-center justify-between"', 'className:"flex flex-wrap items-center justify-between gap-4"'],
        ['className:"flex items-center gap-2"', 'className:"flex flex-wrap items-center gap-2"'],
        ['className:"flex min-w-0 items-center gap-1"', 'className:"flex min-w-0 flex-wrap items-center gap-1"'],
    ] as [$before, $after]) {
        $overview = replaceAdminFragment($overview, $before, $after);
    }

    // Retain the existing date presets and custom range picker.
    $content = strpos($overview, 'Q.jsxs(c8e,{children:');
    if ($content === false) {
        throw new RuntimeException('Overview card content not found.');
    }
    $overview = substr($overview, 0, $content)
        . 'Q.jsx(c8e,{children:Q.jsx(XboardUsageContent,{data:d,metric:e,loading:usageLoading,error:usageError,retry:retryUsage})})]})}';
    $bundle = substr($bundle, 0, $start) . $overview . substr($bundle, $end);

    $statusDot = 'Q.jsx("div",{className:Im("size-2.5 rounded-full ring-2 ring-offset-2",s?"bg-green-500 ring-green-500/20":"bg-gray-300 ring-gray-300/20","transition-all duration-300")})';
    $bundle = replaceAdminFragment($bundle, $statusDot,
        'Q.jsx(XboardOnlineIPs,{user:e,className:"h-5 w-5 shrink-0",children:' . $statusDot . '})');

    $devicesStart = strpos($bundle, 'cell:({row:e})=>{const t=e.original.device_limit,n=e.original.online_count||0;');
    $devicesEnd = $devicesStart === false ? false : strpos($bundle, '},enableSorting:!0,enableHiding:!1}', $devicesStart);
    if ($devicesStart === false || $devicesEnd === false) {
        throw new RuntimeException('User device cell not found.');
    }
    $bundle = substr($bundle, 0, $devicesStart)
        . 'cell:XboardUserDevicesCell' . substr($bundle, $devicesEnd + 1);

    $trafficStart = strpos($bundle, 'cell:({row:e})=>{const t=RS(e.original?.total_used),');
    $trafficEnd = $trafficStart === false ? false : strpos($bundle, '},{accessorKey:"transfer_enable"', $trafficStart);
    if ($trafficStart === false || $trafficEnd === false) {
        throw new RuntimeException('User traffic cell not found.');
    }
    $bundle = substr($bundle, 0, $trafficStart)
        . 'cell:XboardUsedTrafficCell},'
        . '{accessorKey:"today_traffic",header:({column:e})=>Q.jsx(eQt,{column:e,title:r("nodeTraffic.today.column")}),'
        . 'cell:XboardTodayTrafficCell,enableSorting:!0,enableColumnFilter:!1'
        . substr($bundle, $trafficEnd);

    $balanceStart = strpos($bundle, '{accessorKey:"balance",header:({column:e})=>Q.jsx(eQt,{column:e,title:r("columns.balance")})');
    $registerStart = $balanceStart === false ? false : strpos($bundle,
        '{accessorKey:"created_at",header:({column:e})=>Q.jsx(eQt,{column:e,title:r("columns.register_time")})', $balanceStart);
    if ($balanceStart === false || $registerStart === false) {
        throw new RuntimeException('User balance and commission columns not found.');
    }
    $bundle = substr($bundle, 0, $balanceStart)
        . '{accessorKey:"last_online_at",header:({column:e})=>Q.jsx(eQt,{column:e,title:r("dialog.fields.lastOnlineAt")}),'
        . 'cell:({row:e})=>Q.jsx("div",{className:"whitespace-nowrap",children:e.original.last_online_at?SS(e.original.last_online_at):"—"}),'
        . 'enableSorting:!0,size:180},'
        . '{accessorKey:"remarks",header:({column:e})=>Q.jsx(eQt,{column:e,title:r("edit.form.remarks")}),'
        . 'cell:({row:e})=>Q.jsx("div",{className:"truncate",style:{maxWidth:"160px"},title:e.original.remarks||"",children:e.original.remarks||"—"}),'
        . 'enableSorting:!1,enableHiding:!1,size:160},' . substr($bundle, $registerStart);

    // Preserve the expiry badge and its tooltip; copy the full date/time (or
    // the permanent label) with the same clipboard helper as the email cell.
    $bundle = replaceAdminFragment($bundle,
        'Q.jsx(Xot,{className:"block w-full",children:Q.jsx(nKt',
        'Q.jsx(Xot,{type:"button",className:"block w-full cursor-pointer rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring",'
        . '"aria-label":r("copyExpiry",{value:null==t?r("columns.expire_status.permanent"):SS(t)}),'
        . 'onClick:async e=>{e.stopPropagation();const n=await IS(null==t?r("columns.expire_status.permanent"):SS(t));'
        . 'gE[n?"success":"error"](r(n?"common:copy.success":"common:copy.failed"))},children:Q.jsx(nKt');

    // The node columns are rebuilt on every render and flexRender treats a
    // function cell as a component type; an inline cell would remount, and
    // close, the dialog on each 30s list refresh.
    $bundle = replaceAdminFragment($bundle,
        'cell:({row:e})=>Q.jsxs("div",{className:"flex items-center space-x-2 px-4",children:[Q.jsx(Olt,{className:"size-4"}),Q.jsx("span",{className:"font-medium",children:e.getValue("online")})]})',
        'cell:XboardNodeOnlineUsersCell');

    // Requests cancelled by their caller are not failures to report.
    $bundle = replaceAdminFragment($bundle,
        'TL.interceptors.response.use(e=>e?.data||{code:-1,message:lL.t("common:http.unknownError")},e=>{',
        'TL.interceptors.response.use(e=>e?.data||{code:-1,message:lL.t("common:http.unknownError")},e=>{if(BN.isCancel(e))return Promise.reject(e);');

    // Sort nodes by the same upload + download byte total shown in the cell.
    $bundle = replaceAdminFragment($bundle,
        '{id:"traffic",header:({column:e})=>Q.jsx(eQt,{column:e,title:t("columns.traffic.title"),tooltip:t("columns.traffic.tooltip")})',
        '{id:"traffic",accessorFn:e=>(e.u||0)+(e.d||0),header:({column:e})=>Q.jsx(eQt,{column:e,title:t("columns.traffic.title"),tooltip:t("columns.traffic.tooltip")})');
    $bundle = replaceAdminFragment($bundle,
        '},size:120,enableSorting:!1,enableHiding:!0},{id:"actions"',
        '},size:120,enableSorting:!0,enableHiding:!0},'
        // Today's raw node traffic from the daily stats, next to the cycle total.
        . '{accessorKey:"today_traffic",header:({column:e})=>Q.jsx(eQt,{column:e,title:t("columns.todayTraffic.title"),tooltip:t("columns.todayTraffic.tooltip")}),'
        . 'cell:({row:e})=>Q.jsx("span",{className:"whitespace-nowrap text-xs tabular-nums text-muted-foreground",children:RS(e.original.today_traffic||0)}),'
        . 'size:100,enableSorting:!0,enableHiding:!0},'
        // The node build's version, from its latest status report.
        . '{id:"node_version",accessorFn:e=>e.metrics?.version||"",header:({column:e})=>Q.jsx(eQt,{column:e,title:t("columns.nodeVersion.title"),tooltip:t("columns.nodeVersion.tooltip")}),'
        . 'cell:XboardNodeVersionCell,size:130,enableSorting:!0,enableHiding:!0},{id:"actions"');

    // The node list describes legacy group values rather than reproduce them
    // ("01" is listed as group "1"). Send group_ids only when the selection
    // the admin sees differs from the one the dialog opened with (g holds the
    // group options), so saving other fields, or removing and re-adding a
    // group, keeps the stored value; save() writes whatever is sent.
    $bundle = replaceAdminFragment($bundle,
        '{transfer_enable_gb:r,...s}=t;(await qL({...s,type:l,transfer_enable:i}))',
        '{transfer_enable_gb:r,...s}=t;o?.id&&s.id===o.id&&XboardSameGroupSelection(s.group_ids,o.group_ids,g)&&delete s.group_ids;'
        . '(await qL({...s,type:l,transfer_enable:i}))');

    // Key node rows by node ID so selections and per-row state follow the node
    // when the 30s list refresh changes the order.
    $bundle = replaceAdminFragment($bundle,
        'NGt({data:_||[],columns:Z5t(w,e,b),',
        'NGt({data:_||[],columns:Z5t(w,e,b),getRowId:e=>String(e.id),');

    // How long a device-limit ban lasts, sent to nodes with the bans.
    foreach ([
        ['device_limit_mode:yy().nullable(),server_ws_enable:uy()', 'device_limit_mode:yy().nullable(),device_ban_minutes:yy().nullable(),server_ws_enable:uy()'],
        ['device_limit_mode:0,server_ws_enable:!1', 'device_limit_mode:0,device_ban_minutes:5,server_ws_enable:!1'],
        ['Q.jsx($y,{control:r.control,name:"server_ws_enable"',
            'Q.jsx($y,{control:r.control,name:"device_ban_minutes",render:({field:t})=>Q.jsx(XboardDeviceBanMinutes,{field:t,t:e})}),'
            . 'Q.jsx($y,{control:r.control,name:"server_ws_enable"'],
    ] as [$before, $after]) {
        $bundle = replaceAdminFragment($bundle, $before, $after);
    }

    // New Naive nodes terminate TLS by default. Keep saved zeroes for local backends.
    $bundle = replaceAdminFragment($bundle,
        'e5t=(e,t)=>py({tls:yy().default(0),',
        'e5t=(e,t)=>py({tls:yy().default(1),');
    // The public SNI also applies when the local proxy terminates TLS.
    // Only the ECH key belongs to the node. Naive requires certificate verification.
    $naiveStart = strpos($bundle, 't5t=({form:e,t:t})=>');
    $naiveEnd = strpos($bundle, ',n5t=e=>py({transport:');
    if ($naiveStart === false || $naiveEnd === false || $naiveEnd <= $naiveStart) {
        throw new RuntimeException('Naive form not found.');
    }
    $naive = substr($bundle, $naiveStart, $naiveEnd - $naiveStart);
    $naive = replaceAdminFragment($naive, '1==e.watch("tls")&&Q.jsxs(Q.Fragment,', 'Q.jsxs(Q.Fragment,');
    $naive = replaceAdminFragment($naive, 'Q.jsx(x4t,{form:e,t:t,prefix:"tls_settings.ech"})',
        '1==e.watch("tls")&&Q.jsx(x4t,{form:e,t:t,prefix:"tls_settings.ech"})');
    $bundle = substr_replace($bundle, $naive, $naiveStart, $naiveEnd - $naiveStart);
    $bundle = replaceAdminFragment($bundle,
        ',Q.jsx($y,{control:e.control,name:"tls_settings.allow_insecure",render:({field:e})=>Q.jsxs(Gy,{children:['
        . 'Q.jsx(Zy,{className:"text-[12px] font-mono text-foreground/80",children:t("dynamic_form.naive.tls_settings.allow_insecure")}),'
        . 'Q.jsx("div",{className:"py-2 text-center",children:Q.jsx(Yy,{children:Q.jsx(oZt,{checked:e.value,onCheckedChange:e.onChange})})})]})})',
        '');

    // Hysteria2 gecko obfs and the Snell node type; the form lives in
    // usage-components.js. Function declarations there are hoisted, so the
    // protocol registry can call them while the bundle is still evaluating.
    foreach ([
        ['Q.jsx(xzt,{children:Q.jsx(Lzt,{value:"salamander",children:t("dynamic_form.hysteria.obfs.type.salamander")})})',
            'Q.jsxs(xzt,{children:[Q.jsx(Lzt,{value:"salamander",children:t("dynamic_form.hysteria.obfs.type.salamander")}),'
            . 'Q.jsx(Lzt,{value:"gecko",children:t("dynamic_form.hysteria.obfs.type.gecko")})]})'],
        ['e.AnyTLS="anytls",e))(iqt||{})', 'e.AnyTLS="anytls",e.Snell="snell",e))(iqt||{})'],
        ['{type:"anytls",label:"AnyTLS"}],sqt=', '{type:"anytls",label:"AnyTLS"},{type:"snell",label:"Snell"}],sqt='],
        ['anytls:"#7E57C2"}', 'anytls:"#7E57C2",snell:"#3F51B5"}'],
        ['color:sqt[iqt.Mieru]}];function x5t(',
            'color:sqt[iqt.Mieru]},{value:iqt.Snell,label:"Snell",color:sqt[iqt.Snell]}];function x5t('],
        ['mieru:{schema:n5t(t),component:r5t}}))',
            'mieru:{schema:n5t(t),component:r5t},snell:{schema:XboardSnellSchema(t),component:XboardSnellForm}}))'],
    ] as [$before, $after]) {
        $bundle = replaceAdminFragment($bundle, $before, $after);
    }

    $translations = file_get_contents($root . '/resources/js/admin/usage-locales.json');
    json_decode($translations, true, 512, JSON_THROW_ON_ERROR);
    $localeSetup = "for (const [language, additions] of Object.entries({$translations})) {\n"
        . "  const resources = window.XBOARD_TRANSLATIONS?.[language];\n"
        . "  if (!resources) continue;\n"
        . "  resources.dashboard.usage = additions.usage;\n"
        . "  resources.user.onlineIPs = additions.onlineIPs;\n"
        . "  resources.user.nodeTraffic = additions.nodeTraffic;\n"
        . "  resources.user.copyExpiry = additions.copyExpiry;\n"
        . "  resources.user.deviceBan = additions.deviceBan.user;\n"
        . "  resources.settings.server.device_ban_minutes = additions.deviceBan.setting;\n"
        . "  resources.server.onlineUsers = additions.onlineUsers;\n"
        . "  resources.server.columns.todayTraffic = additions.todayTraffic;\n"
        . "  resources.server.columns.nodeVersion = additions.nodeVersion;\n"
        . "  resources.server.dynamic_form.hysteria.obfs.type.gecko = additions.nodeForm.gecko;\n"
        . "  Object.assign(resources.server.dynamic_form.naive.tls, additions.nodeForm.naiveTLS);\n"
        . "  resources.server.dynamic_form.snell = additions.nodeForm.snell;\n}\n";
    $components = file_get_contents($root . '/resources/js/admin/usage-components.js');
    $output = $localeSetup . $bundle . "\n" . $components;
    $file = 'assets/index-usage-' . substr(hash('sha256', $output), 0, 12) . '.js';

    $manifestPath = $admin . '/manifest.json';
    $manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $previousFile = $manifest['index.html']['file'];
    $isCustomized = preg_match('#^assets/index-usage-[a-f0-9]{12}\.js$#', $previousFile) === 1;
    if ($previousFile !== $originalFile && !$isCustomized) {
        throw new RuntimeException('The admin manifest has unrelated entry changes.');
    }
    $htmlPath = $admin . '/index.html';
    $html = replaceAdminFragment(file_get_contents($htmlPath), './' . $previousFile, './' . $file);

    if (file_put_contents($admin . '/' . $file, $output) === false) {
        throw new RuntimeException('Unable to write the customized admin bundle.');
    }
    $manifest['index.html']['file'] = $file;
    if (file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false
        || file_put_contents($htmlPath, $html) === false) {
        throw new RuntimeException('Unable to update the admin entry.');
    }
    foreach (glob($admin . '/assets/index-usage-*.js') ?: [] as $stale) {
        $name = basename($stale);
        if ($name === basename($file) || preg_match('#^index-usage-([a-f0-9]{12})\.js$#', $name, $match) !== 1) {
            continue;
        }
        // Only remove files this script generated, identified by their own content hash.
        if ($match[1] === substr(hash_file('sha256', $stale), 0, 12)) {
            unlink($stale);
        }
    }
    echo "Built {$file}\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
