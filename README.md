# Xboard

<div align="center">

[![Telegram](https://img.shields.io/badge/Telegram-Channel-blue)](https://t.me/XboardOfficial)
![PHP](https://img.shields.io/badge/PHP-8.2.35+-green.svg)
![MySQL](https://img.shields.io/badge/MySQL-5.7+-blue.svg)
[![License](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

</div>

## 📖 Introduction

Xboard is a modern panel system built on Laravel 11, focusing on providing a clean and efficient user experience.

## ✨ Features

- 🚀 Built with Laravel 12 + Octane for significant performance gains
- 🎨 Redesigned admin interface (React + Shadcn UI)
- 📱 Modern user frontend (Vue3 + TypeScript)
- 🐳 Ready-to-use Docker deployment solution
- 🎯 Optimized system architecture for better maintainability

## 🚀 Quick Start

```bash
git clone -b compose --depth 1 https://github.com/cedar2025/Xboard && \
cd Xboard && \
docker compose run -it --rm \
    -e ENABLE_SQLITE=true \
    -e ENABLE_REDIS=true \
    -e ADMIN_ACCOUNT=admin@demo.com \
    xboard php artisan xboard:install && \
docker compose up -d
```

> After installation, visit: http://SERVER_IP:7001  
> ⚠️ Make sure to save the admin credentials shown during installation

## 📖 Documentation

### 🔄 Upgrade Notice
> 🚨 **Important:** This version involves significant changes. Please strictly follow the upgrade documentation and backup your database before upgrading. Note that upgrading and migration are different processes, do not confuse them.

### Development Guides

- [Plugin Development Guide](./docs/en/development/plugin-development-guide.md) - Complete guide for developing XBoard plugins

### Xray REALITY multiple SNI names

In the existing REALITY camouflage domain/SNI field, enter domains separated by
ASCII commas, for example `site.example.com,www.apple.com`. Enter one shared
camouflage port, for example `443`. Updated xboard-node with the Xray kernel
reads the full list and selects the corresponding domain and port from the
client's SNI. Subscriptions use the first domain by default. Upgrade both the
panel and xboard-node before enabling this; sing-box nodes do not support the
comma-separated field.

### NaiveProxy

Upgrade xboard-node before using Naive. Panel-managed Naive nodes select
sing-box. New nodes terminate TLS by default and need a trusted certificate
configured on the node or through the panel. Existing TLS settings stay in
place. If a local proxy terminates TLS, forward CONNECT requests and their
authentication and padding headers to the node's TCP port on `127.0.0.1`.
The frontend must **replace** any incoming `X-Forwarded-For` with one
verified client IP. Do not append to a client-supplied list. A missing,
invalid or ambiguous IP causes the node to reject the request. A TCP-only
forwarder that cannot set HTTP headers is not sufficient.
Set the public address and port separately from the backend port. When
connecting by IP, enter the certificate domain in the SNI field.

Use these parameters on the customer's subscription URL. Downloaded
configurations contain credentials and must be kept private.

- `flag=naive` exports the first matching node as a NaiveProxy JSON config
  with a local SOCKS listener on `127.0.0.1:1080`. Use `filter` to select a
  node by name or tag. The public connection uses HTTPS in both TLS modes.
- `flag=sing-box-naive` explicitly selects a sing-box build with the Naive
  outbound (1.13.0 or later). A reported older core takes precedence. The
  regular sing-box subscription only includes Naive automatically when the
  client reports a compatible core and either SFM, SFI or
  `with_naive_outbound` in its User-Agent. If a subscription includes Naive
  but no compatible nodes remain, the default template returns HTTP 422
  instead of an unusable empty selection.
- Mihomo subscriptions include Naive when the core reports version 1.19.36
  or later. If filtering leaves no usable nodes in the default template,
  the panel returns HTTP 422. Generic subscriptions keep their existing format.

If a Naive name conflicts with another entry, the subscription appends
` · Naive` and a number if needed. Stored names do not change.

### Deployment Guides

PHP **8.2.35 or later** is required. Use the latest security patch for your PHP release series. Docker deployments must meet this requirement inside the container.

- [Deploy with 1Panel](./docs/en/installation/1panel.md)
- [Deploy with Docker Compose](./docs/en/installation/docker-compose.md)
- [Deploy with aaPanel](./docs/en/installation/aapanel.md)
- [Deploy with aaPanel + Docker](./docs/en/installation/aapanel-docker.md) (Recommended)

### Migration Guides
- [Migrate from v2board dev](./docs/en/migration/v2board-dev.md)
- [Migrate from v2board 1.7.4](./docs/en/migration/v2board-1.7.4.md)
- [Migrate from v2board 1.7.3](./docs/en/migration/v2board-1.7.3.md)

## 🛠️ Tech Stack

- Backend: Laravel 11 + Octane
- Admin Panel: React + Shadcn UI + TailwindCSS
- User Frontend: Vue3 + TypeScript + NaiveUI
- Deployment: Docker + Docker Compose
- Caching: Redis + Octane Cache

## 📷 Preview
![Admin Preview](./docs/images/admin.png)

![User Preview](./docs/images/user.png)

## ⚠️ Disclaimer

This project is for learning and communication purposes only. Users are responsible for any consequences of using this project.

## ❤️ Support The Project

If this project has helped you, donations are appreciated. They help support ongoing maintenance and would make me very happy.

TRC20: `TLypStEWsVrj6Wz9mCxbXffqgt5yz3Y4XB`

## 🌟 Maintenance Notice

This project is currently under light maintenance. We will:
- Fix critical bugs and security issues
- Review and merge important pull requests
- Provide necessary updates for compatibility

However, new feature development may be limited.

## 🔔 Important Notes

1. Restart required after modifying admin path:
```bash
docker compose restart
```

2. For aaPanel installations, restart the Octane daemon process

## 🤝 Contributing

Issues and Pull Requests are welcome to help improve the project.

## 📈 Star History

[![Stargazers over time](https://starchart.cc/cedar2025/Xboard.svg)](https://starchart.cc/cedar2025/Xboard)
