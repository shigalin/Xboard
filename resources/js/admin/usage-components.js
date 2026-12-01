// The admin source is not distributed with XBoard. These components reuse the
// React, query, chart and dialog bindings in the pinned a260c84d admin build.
// scripts/customize-admin.php checks the upstream bundle before inserting them.

function XboardUsageToday() {
  // Application time is UTC+8. Read its calendar fields without a browser-DST
  // offset round trip, then represent that day in the local calendar picker.
  const date = new Date(Date.now() + 8 * 60 * 60 * 1000);
  return new Date(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate());
}

function XboardUsageSummary({ summary = {} }) {
  const h = H.createElement;
  const { t } = jy('dashboard');
  const metric = (title, value, detail, average) => h('div', { className: 'space-y-1' },
    h('div', { className: 'text-sm text-muted-foreground' }, title),
    h('div', { className: 'text-2xl font-bold' }, value),
    h('div', { className: 'text-xs text-muted-foreground' }, detail),
    h('div', { className: 'text-xs text-muted-foreground' }, average)
  );
  return h('div', { className: 'grid grid-cols-2 gap-4' },
    metric(t('usage.users'), Number(summary.active_users || 0).toLocaleString(),
      t('usage.uniqueUsers'), t('usage.avgUsers', { count: summary.avg_daily_users || 0 })),
    metric(t('usage.traffic'), RS(summary.traffic || 0),
      t('usage.trafficBasis'), t('usage.avgTraffic', { value: RS(summary.avg_daily_traffic || 0) }))
  );
}

function XboardUsageTooltip({ active, payload, label }) {
  const h = H.createElement;
  const { t } = jy('dashboard');
  if (!active || !payload?.length) return null;
  return h('div', { className: 'rounded-lg border bg-background p-3 shadow-sm' },
    h('div', { className: 'mb-2 text-sm font-medium' }, label),
    ...payload.map((entry) => h('div', { key: entry.dataKey, className: 'flex items-center gap-2 text-sm' },
      h('span', { className: 'h-2 w-2 rounded-full', style: { backgroundColor: entry.color } }),
      h('span', { className: 'text-muted-foreground' }, entry.name + ': '),
      h('span', { className: 'font-medium' }, entry.dataKey === 'traffic'
        ? RS(entry.value) : t('usage.people', { count: entry.value }))
    ))
  );
}

function XboardUsageContent({ data, metric, loading, error, retry }) {
  const h = H.createElement;
  const { t } = jy('dashboard');
  if (error) return h('div', { className: 'flex h-[400px] items-center justify-center gap-2', role: 'alert' },
    t('usage.loadError'), h(xtt, { variant: 'outline', onClick: () => retry() }, t('usage.retry')));
  if (loading) return h('div', { className: 'flex h-[400px] items-center justify-center', role: 'status' }, t('usage.loading'));

  const users = metric === 'users';
  const key = users ? 'active_users' : 'traffic';
  const color = 'hsl(var(--primary))';
  return h(H.Fragment, null,
    h('p', { className: 'mb-4 text-xs text-muted-foreground' }, t('usage.retention', { date: data?.summary?.available_from })),
    h(XboardUsageSummary, { summary: data?.summary }),
    h('div', { className: 'h-[400px] w-full', 'aria-label': t(users ? 'usage.dailyUsers' : 'usage.dailyTraffic') },
      h(LSt, { width: '100%', height: '100%' },
        h(QWt, { data: data?.list || [], margin: { top: 20, right: 20, left: 0, bottom: 0 } },
          h('defs', null, h('linearGradient', { id: 'usageGradient', x1: '0', y1: '0', x2: '0', y2: '1' },
            h('stop', { offset: '0%', stopColor: color, stopOpacity: 0.2 }),
            h('stop', { offset: '100%', stopColor: color, stopOpacity: 0.02 }))),
          h(WVt, { dataKey: 'date', axisLine: false, tickLine: false,
            tick: { fill: 'hsl(var(--muted-foreground))', fontSize: 12 }, tickFormatter: (date) => date.slice(5) }),
          h(QVt, { axisLine: false, tickLine: false, allowDecimals: !users,
            tick: { fill: 'hsl(var(--muted-foreground))', fontSize: 12 },
            tickFormatter: (value) => users ? t('usage.people', { count: value }) : RS(value) }),
          h(NBt, { strokeDasharray: '3 3', vertical: false, stroke: 'hsl(var(--border))', opacity: 0.3 }),
          h(XCt, { content: h(XboardUsageTooltip) }),
          h(sVt, { key, type: 'monotone', dataKey: key, name: t(users ? 'usage.users' : 'usage.traffic'),
            stroke: color, fill: 'url(#usageGradient)', strokeWidth: 2 })
        )
      )
    )
  );
}

// The end of the user's device-limit ban while it is active, in Unix seconds.
// The list is not polled, so the badge removes itself when the ban ends.
function XboardDeviceBan({ until }) {
  const { t } = jy('user');
  const [ended, setEnded] = H.useState(0);
  const valid = typeof until === 'number' && Number.isFinite(until);
  const remaining = valid ? until * 1000 - Date.now() : 0;
  H.useEffect(() => {
    if (!(remaining > 0)) return undefined;
    const timer = setTimeout(() => setEnded(until), remaining);
    return () => clearTimeout(timer);
  }, [until]);
  if (!(remaining > 0) || ended === until) return null;
  const end = new Date(until * 1000);
  const sameDay = end.toDateString() === new Date().toDateString();
  return H.createElement(nKt, {
    variant: 'destructive',
    className: 'whitespace-nowrap px-1.5 py-0 text-[10px] font-normal',
    title: t('deviceBan.hint', { time: SS(until) }),
  }, t('deviceBan.until', { time: _S(end, sameDay ? 'HH:mm' : 'MM-dd HH:mm') }));
}

function XboardDeviceBanMinutes({ field, t }) {
  const h = H.createElement;
  const label = (key) => t('server.device_ban_minutes.' + key);
  return h(Gy, null,
    h(Zy, { className: 'text-base' }, label('title')),
    h(Yy, null, h(u8e, {
      ...field, type: 'number', min: 1, max: 1440, step: 1, placeholder: label('placeholder'), value: field.value ?? '',
      onChange: (event) => field.onChange(event.target.value ? Number(event.target.value) : null),
    })),
    h(Xy, null, label('description')),
    h(Qy)
  );
}

function XboardUserDevicesCell({ row }) {
  const { t } = jy('user');
  return H.createElement(XboardUserDevices, { user: row.original, t });
}

function XboardUserDevices({ user, t }) {
  const h = H.createElement;
  const limit = user.device_limit;
  const count = user.online_count || 0;
  return h(Zot, { delayDuration: 100 },
    h(Yot, null,
      h(Xot, { asChild: true }, h('div', { className: 'flex flex-wrap items-center gap-1.5' },
        h(XboardOnlineIPs, { user }, h(nKt, {
          variant: 'outline',
          className: Im('min-w-[4rem] justify-center', limit !== null && count >= limit
            ? 'border-destructive/50 bg-destructive/10 text-destructive'
            : 'border-primary/40 bg-primary/5 text-primary/90'),
        }, count + ' / ' + (limit === null ? '∞' : limit))),
        h(XboardDeviceBan, { until: user.device_ban_until }))),
      h(Qot, { side: 'bottom' }, h('p', { className: 'text-sm' },
        limit === null ? t('columns.device_limit.unlimited') : t('columns.device_limit.limited', { count: limit })))
    )
  );
}

function XboardOnlineIPs({ user, children, className }) {
  const h = H.createElement;
  const { t } = jy('user');
  const [open, setOpen] = H.useState(false);
  const focusTitle = H.useCallback((element) => element?.focus(), []);
  const { data, isLoading, isError, refetch } = pC({
    queryKey: ['userOnlineIPs', user.id],
    queryFn: async () => {
      const response = await IL(OL() + '/user/getOnlineIPs', { params: { id: user.id } });
      return response.data;
    },
    // Fetched only when the dialog is opened; no background polling, so the
    // admin UI keeps its previous request pattern.
    enabled: open,
    staleTime: 0,
  });
  let content;
  if (isLoading) content = h('p', { className: 'py-8 text-center text-muted-foreground', role: 'status' }, t('onlineIPs.loading'));
  else if (isError) content = h('div', { className: 'space-y-4 py-8 text-center', role: 'alert' },
    h('p', null, t('onlineIPs.loadError')),
    h(xtt, { variant: 'outline', onClick: () => refetch() }, t('onlineIPs.retry')));
  else if (!data?.length) content = h('p', { className: 'py-8 text-center text-muted-foreground' }, t('onlineIPs.empty'));
  else content = h('div', { style: { maxHeight: 'min(60vh, 480px)', overflow: 'auto' } },
    h('table', { className: 'w-full text-sm' },
      h('thead', null, h('tr', { className: 'border-b text-left text-muted-foreground' },
        h('th', { className: 'p-3' }, 'IP'),
        h('th', { className: 'p-3' }, t('onlineIPs.lastSeen')),
        h('th', { className: 'p-3' }, t('onlineIPs.status')))),
      h('tbody', null, ...data.map((record) => h('tr', { key: record.ip, className: 'border-b' },
        h('td', { className: 'break-all p-3 font-mono' }, record.ip),
        h('td', { className: 'whitespace-nowrap p-3' }, SS(record.last_seen_at)),
        h('td', { className: 'whitespace-nowrap p-3' }, h(nKt, {
          variant: record.is_online ? 'default' : 'secondary',
        }, t(record.is_online ? 'onlineIPs.online' : 'onlineIPs.offline')))
      )))
    ));

  return h(htt, { open, onOpenChange: setOpen },
    h(gtt, { asChild: true }, h('button', {
      type: 'button',
      className: Im('inline-flex cursor-pointer items-center justify-center rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring', className),
      'aria-label': t('onlineIPs.view', { email: user.email }),
      onClick: (event) => {
        event.stopPropagation();
        event.currentTarget.blur();
      },
    }, children)),
    h(ptt, { className: 'max-w-2xl' },
      h(mtt, null,
        h(_tt, { ref: focusTitle, tabIndex: -1, className: 'outline-none' }, t('onlineIPs.title')),
        h(vtt, { className: 'break-all text-sm text-muted-foreground' },
          user.email + ' · ' + t('onlineIPs.description'))),
      content
    )
  );
}

function XboardUsedTrafficCell({ row }) {
  return H.createElement(XboardNodeTraffic, { user: row.original });
}

function XboardTodayTrafficCell({ row }) {
  return H.createElement(XboardNodeTraffic, { user: row.original, today: true });
}

function XboardNodeTraffic({ user, today = false }) {
  const h = H.createElement;
  const { t } = jy('user');
  const mobile = p8e();
  const todayMobile = today && mobile;
  const [open, setOpen] = H.useState(false);
  const focusTitle = H.useCallback((element) => element?.focus(), []);
  const label = today ? 'nodeTraffic.today.' : 'nodeTraffic.';
  const { data, isFetching, isError, refetch } = pC({
    queryKey: ['userNodeTraffic', user.id, today ? 'today' : 'cycle'],
    queryFn: async () => {
      const params = { id: user.id };
      if (today) params.period = 'today';
      const response = await IL(OL() + '/user/getNodeTraffic', { params });
      return response.data;
    },
    enabled: open,
    staleTime: 0,
  });
  const percent = user.transfer_enable > 0 ? (user.total_used / user.transfer_enable) * 100 : 0;
  let content;
  // Hide old cached totals while reopening, especially after a traffic reset.
  if (isFetching) content = h('p', { className: 'py-8 text-center text-muted-foreground', role: 'status' }, t('nodeTraffic.loading'));
  else if (isError) content = h('div', { className: 'space-y-4 py-8 text-center', role: 'alert' },
    h('p', null, t('nodeTraffic.loadError')),
    h(xtt, { variant: 'outline', onClick: () => refetch() }, t('nodeTraffic.retry')));
  else if (data) {
    const summary = data.summary;
    content = h('div', { className: 'space-y-4' },
      h('div', { className: 'flex flex-wrap gap-4 text-sm' },
        h('span', null, t(label + 'used', { value: RS(summary.total_used) })),
        !today ? h('span', null, t('nodeTraffic.attributed', { value: RS(summary.attributed_total) })) : null),
      !today && summary.recorded_from ? h('p', { className: 'text-xs text-muted-foreground' },
        t('nodeTraffic.recordedFrom', { date: SS(summary.recorded_from) })) : null,
      summary.unattributed_total > 0 ? h('p', { className: 'rounded-md border p-3 text-sm', role: 'note' },
        t('nodeTraffic.unattributed', { value: RS(summary.unattributed_total) })) : null,
      summary.inconsistent ? h('p', { className: 'text-sm text-destructive', role: 'alert' }, t('nodeTraffic.inconsistent')) : null,
      !data.list.length ? h('p', { className: 'py-8 text-center text-muted-foreground' }, t(label + 'empty'))
        : h('div', { style: { maxHeight: 'min(60vh, 480px)', overflow: 'auto' } },
          h('table', { className: 'w-full text-sm' },
            h('thead', null, h('tr', { className: 'border-b text-left text-muted-foreground' },
              ...['node', 'upload', 'download'].map((key) => h('th', { key, className: 'whitespace-nowrap p-3' }, t('nodeTraffic.' + key))))),
            h('tbody', null, ...data.list.map((record) => h('tr', { key: record.server_id, className: 'border-b' },
              h('td', { className: 'p-3', style: { minWidth: '160px', overflowWrap: 'anywhere' } },
                record.server_name, h('span', { className: 'ml-2 text-xs text-muted-foreground' },
                  '#' + record.server_id + (record.deleted ? ' · ' + t('nodeTraffic.deleted') : ''))),
              h('td', { className: 'whitespace-nowrap p-3' }, RS(record.upload)),
              h('td', { className: 'whitespace-nowrap p-3' }, RS(record.download))
            )))))
    );
  }

  return h(htt, { open, onOpenChange: setOpen },
    h(gtt, { asChild: true }, h('button', {
      type: 'button',
      className: Im(todayMobile ? 'inline-block max-w-full text-right' : 'w-full text-left',
        'space-y-1 rounded hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring'),
      title: t(label + 'title'),
      'aria-label': t(label + 'view', { email: user.email }),
      onClick: (event) => {
        event.stopPropagation();
        event.currentTarget.blur();
      },
    },
    h('span', { className: todayMobile ? 'block text-sm' : 'flex justify-between gap-2 text-sm' },
      h('span', { className: todayMobile ? 'flex flex-wrap justify-end gap-x-1' : 'whitespace-nowrap' },
        h('span', { className: 'whitespace-nowrap underline decoration-dotted underline-offset-4' }, RS(today ? user.today_traffic || 0 : user.total_used)),
        h('span', { className: Im('whitespace-nowrap text-xs text-muted-foreground', !todayMobile && 'ml-1') },
          t('nodeTraffic.usedNodes', { count: (today ? user.today_node_count : user.used_node_count) || 0 }))),
      !today ? h('span', { className: 'text-xs text-muted-foreground' }, percent.toFixed(1) + '%') : null),
    !today ? h('span', { className: 'block h-1.5 w-full rounded-full bg-secondary' },
      h('span', { className: Im('block h-full rounded-full transition-all', percent > 90 ? 'bg-destructive' : 'bg-primary'),
        style: { width: Math.max(0, Math.min(percent, 100)) + '%' } })) : null)),
    h(ptt, { className: 'max-w-2xl', style: { maxHeight: '90vh', overflowY: 'auto' } },
      h(mtt, null,
        h(_tt, { ref: focusTitle, tabIndex: -1, className: 'outline-none' }, t(label + 'title')),
        h(vtt, { className: 'break-all text-sm text-muted-foreground' }, user.email + ' · ' + t(label + 'description'))),
      h('div', { className: 'space-y-4', style: { minWidth: 0, padding: mobile ? '0 16px 16px' : undefined } },
        content,
        h('div', { className: 'flex justify-end' },
          h(xtt, { variant: 'outline', onClick: () => setOpen(false) }, t('common:close'))))
    )
  );
}

// Whether the node dialog's group selection, as the admin sees it, is the one
// the dialog opened with. The selector shows only values that are group
// options and keeps only those once the admin edits it, so removing and
// re-adding a group drops legacy values it never showed (" 3" with no group
// row). Compare the shown selections as sets: an unchanged selection keeps
// the stored value, including values the selector cannot show.
function XboardSameGroupSelection(current, initial, options) {
  const shown = new Set((options || []).map((option) => String(option.value)));
  const visible = (values) => [...new Set((values || []).map(String).filter((value) => shown.has(value)))].sort();
  return JSON.stringify(visible(current)) === JSON.stringify(visible(initial));
}

// Three cases: the node reported its version, it reports status but no version
// (an older build), or the panel has no recent status from it.
function XboardNodeVersionCell({ row }) {
  const { t } = jy('server');
  const { metrics, load_status: load } = row.original;
  const reports = Boolean(metrics || load);
  const version = metrics?.version;
  if (!version) {
    return H.createElement('span', {
      className: 'whitespace-nowrap text-xs text-muted-foreground',
      title: t(reports ? 'columns.nodeVersion.unreportedHint' : 'columns.nodeVersion.unknownHint'),
    }, reports ? t('columns.nodeVersion.unreported') : '—');
  }
  // Builds without a release tag use the full commit hash as their version.
  const label = /^[0-9a-f]{40}$/.test(version) ? version.slice(0, 7) : version;
  return H.createElement('span', {
    className: 'inline-block truncate align-middle font-mono text-xs',
    style: { maxWidth: 'min(180px, 100%)' },
    title: version,
  }, label);
}

function XboardNodeOnlineUsersCell({ row }) {
  return H.createElement(XboardNodeOnlineUsers, { node: row.original });
}

function XboardNodeOnlineUsers({ node }) {
  const h = H.createElement;
  const { t } = jy('server');
  const mobile = p8e();
  const queryClient = lC();
  const [open, setOpen] = H.useState(false);
  // Keep the dialog on the node that was opened, even if the row data behind
  // this cell changes on a list refresh.
  const [target, setTarget] = H.useState({ opening: 0 });
  const instanceId = H.useId();
  const reported = node.online ?? 0;
  const focusTitle = H.useCallback((element) => element?.focus(), []);
  // Keep the current result through the exit animation. Reopening uses a new key.
  const queryKey = ['nodeOnlineUsers', target.id, instanceId, target.opening];
  const { data, isFetching, isError, refetch } = pC({
    queryKey,
    queryFn: async ({ signal }) => {
      const response = await IL(OL() + '/server/manage/getOnlineUsers', { params: { id: target.id }, signal });
      return response.data;
    },
    enabled: open,
    staleTime: 0,
    gcTime: 0,
  });
  let content;
  if (isError && !isFetching) content = h('div', { className: 'space-y-4 py-8 text-center', role: 'alert' },
    h('p', null, t('onlineUsers.loadError')),
    h(xtt, { variant: 'outline', onClick: () => refetch() }, t('onlineUsers.retry')));
  else if (!data) content = h('p', { className: 'py-8 text-center text-muted-foreground', role: 'status' }, t('onlineUsers.loading'));
  else content = h('div', { className: 'space-y-4' },
    h('p', { className: 'text-sm' }, t('onlineUsers.summary', { count: data.total, reported: data.reported_online })),
    !data.list.length ? h('p', { className: 'py-8 text-center text-muted-foreground' }, t('onlineUsers.empty'))
      : h('div', { style: { maxHeight: mobile ? undefined : 'min(60vh, 480px)', overflow: 'auto' } },
        h('table', { className: 'w-full text-sm', style: { minWidth: '600px' } },
          h('thead', null, h('tr', { className: 'border-b text-left text-muted-foreground' },
            ...['id', 'email', 'ipCount', 'lastSeen'].map((key) => h('th', { key, className: 'whitespace-nowrap p-3' }, t('onlineUsers.' + key))))),
          h('tbody', null, data.list.map((user) => h('tr', { key: user.id, className: 'border-b' },
            h('td', { className: 'p-3 font-mono' }, user.id),
            h('td', { className: 'break-all p-3' }, user.email),
            h('td', { className: 'p-3' }, user.online_ip_count),
            h('td', { className: 'whitespace-nowrap p-3' }, SS(user.last_seen_at))
          ))))));
  const changeOpen = (next) => {
    if (next) setTarget((value) => ({ id: node.id, name: node.name, opening: value.opening + 1 }));
    // An abandoned request can hold the browser connection the next opening needs.
    else queryClient.cancelQueries({ queryKey, exact: true });
    setOpen(next);
  };

  return h(htt, { open, onOpenChange: changeOpen },
    h(gtt, { asChild: true }, h('button', {
      type: 'button',
      className: 'flex cursor-pointer items-center space-x-2 rounded px-4 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
      'aria-label': t('onlineUsers.view', { name: node.name, reported }),
      onClick: (event) => {
        event.stopPropagation();
        event.currentTarget.blur();
      },
    }, h(Olt, { className: 'size-4' }),
    h('span', { className: 'font-medium underline decoration-dotted underline-offset-4' }, reported))),
    h(ptt, { className: 'max-w-2xl', drawerClassName: 'overflow-hidden', style: { maxHeight: '90vh', overflowY: 'auto' } },
      h(mtt, { className: 'shrink-0' },
        h(_tt, { ref: focusTitle, tabIndex: -1, className: 'outline-none' }, t('onlineUsers.title')),
        h(vtt, { className: 'break-all text-sm text-muted-foreground' }, target.name + ' · ' + t('onlineUsers.description'))),
      h('div', { className: mobile ? 'flex min-h-0 flex-col gap-4' : 'space-y-4', style: { minWidth: 0, padding: mobile ? '0 16px 16px' : undefined } },
        h('div', { className: mobile ? 'min-h-0 overflow-y-auto' : undefined }, content),
        h('div', { className: 'flex shrink-0 justify-end gap-2' },
          h(xtt, { variant: 'outline', disabled: isFetching, onClick: () => refetch() }, t('onlineUsers.refresh')),
          h(xtt, { variant: 'outline', onClick: () => changeOpen(false) }, t('common:close'))))
    )
  );
}

// The fields need defaults: a field the form registers without one changes the
// form values on mount, and that change is written back over the settings of
// the node being edited.
function XboardSnellSchema(routing) {
  return py({
    version: yy().default(5),
    psk_mode: cy().default('user'),
    psk: cy().default(''),
    obfs_mode: cy().default('none'),
    mode: cy().default('default'),
    shadow_tls: py({
      enabled: uy().default(!1),
      server: cy().nullable().default(''),
      server_port: yy().default(443),
      password: cy().nullable().default(''),
    }).nullable().default({}),
    routing: routing.optional().default({}),
  });
}

function XboardSnellForm({ form, t }) {
  const h = H.createElement;
  const label = (key) => h(Zy, { className: 'text-[12px] font-mono text-foreground/80' }, t(key));
  const pskMode = form.watch('psk_mode') || 'user';
  const sharedUserkey = pskMode === 'shared_userkey';
  const select = (name, options, fallback, parse = (value) => value, format = (value) => String(value || fallback)) => h($y, {
    key: name,
    control: form.control,
    name,
    render: ({ field }) => h(Gy, { className: 'flex-1' },
      label('dynamic_form.snell.' + name + '.label'),
      h(Yy, null,
        h(yzt, { value: format(field.value), onValueChange: (value) => field.onChange(parse(value)) },
          h(Czt, { className: 'font-mono text-xs' }, h(wzt, null)),
          h(Nzt, null, h(xzt, null, options.map((option) =>
            h(Lzt, { key: option, value: option, className: 'cursor-pointer' }, name === 'psk_mode' ? t('dynamic_form.snell.psk_mode.' + option) : option))))))),
  });
  const generate = (name) => {
    const bytes = crypto.getRandomValues(new Uint8Array(24));
    form.setValue(name, window.btoa(String.fromCharCode(...bytes)), { shouldDirty: true });
  };

  const input = (name, props) => h($y, {
    key: name,
    control: form.control,
    name,
    render: ({ field }) => h(Gy, { className: 'flex-1' },
      label('dynamic_form.snell.' + name + '.label'),
      h(Yy, null, h(u8e, { className: 'font-mono text-xs', ...field, ...props(field) }))),
  });
  const shadowTLS = Boolean(form.watch('shadow_tls.enabled'));

  return h(H.Fragment, null,
    select('psk_mode', ['user', 'shared_userkey', 'shared'], 'user'),
    h('div', { className: 'flex gap-2' },
      select('version', ['5', '6'], 5, Number),
      form.watch('version') == 6
        ? select('mode', ['default', 'unshaped'], 'default')
        // ShadowTLS replaces the v5 obfs layer.
        : shadowTLS ? null : select('obfs_mode', ['none', 'http'], 'none')),
    h('div', { className: 'flex gap-2' },
      select('shadow_tls.enabled', ['off', 'on'], 'off', (value) => value === 'on', (value) => value ? 'on' : 'off'),
      shadowTLS ? input('shadow_tls.server', (field) => ({
        value: field.value || '',
        placeholder: t('dynamic_form.snell.shadow_tls.server.placeholder'),
      })) : null,
      shadowTLS ? input('shadow_tls.server_port', (field) => ({
        type: 'number',
        value: field.value || 443,
        onChange: (event) => field.onChange(Number(event.target.value) || 443),
      })) : null),
    shadowTLS && pskMode !== 'shared' ? h($y, {
      control: form.control,
      name: 'shadow_tls.password',
      render: ({ field }) => h(Gy, null,
        label('dynamic_form.snell.shadow_tls.password.label'),
        h(Yy, null, h('div', { className: 'flex gap-2' },
          h(u8e, {
            className: 'font-mono text-xs', ...field, type: 'text', autoComplete: 'new-password', value: field.value || '',
            placeholder: sharedUserkey ? t('dynamic_form.snell.shadow_tls.password.optional') : undefined,
          }),
          h(xtt, {
            type: 'button', variant: 'outline', size: 'icon', className: 'h-9 w-9 shrink-0',
            title: t('dynamic_form.snell.shadow_tls.password.generate'), 'aria-label': t('dynamic_form.snell.shadow_tls.password.generate'),
            onClick: () => generate('shadow_tls.password'),
          }, h(YXt, { icon: 'lucide:rotate-cw', className: 'h-4 w-4' }))))),
    }) : null,
    pskMode === 'user' ? null : h($y, {
      control: form.control,
      name: 'psk',
      render: ({ field }) => h(Gy, null,
        label('dynamic_form.snell.psk.label'),
        h(Yy, null, h('div', { className: 'flex gap-2' },
          h(u8e, { className: 'font-mono text-xs', placeholder: t('dynamic_form.snell.psk.placeholder'), ...field }),
          h(xtt, {
            type: 'button', variant: 'outline', size: 'icon', className: 'h-9 w-9 shrink-0',
            title: t('dynamic_form.snell.psk.generate'), 'aria-label': t('dynamic_form.snell.psk.generate'),
            onClick: () => generate('psk'),
          }, h(YXt, { icon: 'lucide:rotate-cw', className: 'h-4 w-4' }))))),
    }));
}
