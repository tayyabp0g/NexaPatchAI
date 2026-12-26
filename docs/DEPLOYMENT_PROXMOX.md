# Deploy NexaPatch AI on an Ubuntu Server VM

This setup uses Docker Compose, Apache 2, PHP 8.4, MariaDB and Laravel queue workers.

## 1. Create the Ubuntu VM

Recommended:

- Ubuntu 24.04 LTS
- 4 GB RAM minimum
- 8 GB RAM recommended
- 40 GB disk minimum
- Static/private IP
- SSH available from your administration network; keep app port `8080` local to the VM

For HTTPS without a custom domain, use Tailscale Funnel in front of the
localhost-only port `8080`. Do not expose the app port directly to the internet.

## 2. Install Docker

```bash
sudo apt update
sudo apt install -y ca-certificates curl git
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc

echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo \"$VERSION_CODENAME\") stable" | sudo tee /etc/apt/sources.list.d/docker.list >/dev/null

sudo apt update
sudo apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo systemctl enable --now docker
sudo usermod -aG docker $USER
```

Log out and back in after the final command.

## 3. Clone the project

```bash
git clone https://github.com/tayyabp0g/NexaPatchAI.git
cd NexaPatchAI
cp .env.production.example .env.production
nano .env.production
```

Set at minimum:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://REPLACE_WITH_TAILSCALE_FQDN
APP_KEY=
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.your-provider.example
MAIL_PORT=587
MAIL_USERNAME=your-smtp-username
MAIL_PASSWORD=your-smtp-password
MAIL_FROM_ADDRESS=noreply@your-verified-sender.example
DB_PASSWORD=a-long-random-database-password
DB_ROOT_PASSWORD=a-long-random-root-password
GEMINI_API_KEY=
SEED_DEMO_USERS=false
SEED_DEMO_PASSWORD=
SCAN_MODE=queue
```

If `SEED_DEMO_USERS=true`, set a unique `SEED_DEMO_PASSWORD` before running
the database seeder. The seeder refuses to create demo accounts without one.

Generate an application key locally or inside a running container:

```bash
docker run --rm -it php:8.3-cli php -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;' 
```

Set the result as:

```env
APP_KEY=base64:YOUR_GENERATED_VALUE
```

Do not reuse demo passwords or commit `.env.production`.

Public registration sends an email verification link, and unverified users cannot sign in. Configure a real SMTP provider and a sender address accepted by that provider before enabling public registration. Use the provider's app password/API SMTP credential, not an account's normal login password. Keep the SMTP credential only in the server's private `.env.production`; never paste it into chat or commit it. The verification link uses the public `APP_URL`, so set that to the final HTTPS URL before testing email delivery.

For typical STARTTLS submission, use `MAIL_SCHEME=smtp` with port `587`; for implicit TLS, use `MAIL_SCHEME=smtps` with port `465`. Confirm the correct values with your provider.

Laravel trusts forwarded proxy headers so HTTPS verification links work behind a TLS-terminating proxy. Keep the app's upstream port bound to localhost when using this setup; do not expose port `8080` directly to the internet.

## 4. Start the services

The Compose file reads database passwords from shell variables or `.env`.
Use a separate `.env` file for Compose passwords. The app port is bound to
localhost because Tailscale Funnel is the public HTTPS entry point:

```bash
cat > .env <<'EOF'
APP_PORT=127.0.0.1:8080
DB_PASSWORD=a-long-random-database-password
DB_ROOT_PASSWORD=a-long-random-root-password
EOF

docker compose up -d --build
docker compose ps
docker compose logs -f app
```

The app container runs migrations automatically and starts Apache, Laravel queue
workers and the scheduler.

Access the app through its HTTPS proxy. Do not add a public firewall rule for port `8080`. If a firewall is enabled, allow SSH only from your administration network, then enable it:

```bash
sudo ufw allow from YOUR_ADMIN_IP to any port 22 proto tcp
sudo ufw enable
```

## 5. Add HTTPS

Set `APP_URL` to the canonical Tailscale HTTPS URL so Laravel generates secure
asset and form URLs. No custom domain is required. Tailscale Funnel provides
`https://<device>.<tailnet>.ts.net`. For private access only, use
`tailscale serve` instead.

Install Tailscale inside the Ubuntu container and authenticate it:

```bash
curl -fsSL https://tailscale.com/install.sh | sh
sudo tailscale up --ssh
```

Enable Funnel for the tailnet in the Tailscale admin console, then publish the
localhost-only app port:

```bash
sudo tailscale funnel --bg 8080
sudo tailscale funnel status
```

The Funnel URL is the `APP_URL` value. Keep `SESSION_SECURE_COOKIE=true` and
leave `SESSION_DOMAIN` unset.

Laravel sessions are stored in MariaDB so they survive app-container restarts.
Keep `SESSION_DRIVER=database` and `SESSION_SECURE_COOKIE=true` for HTTPS;
leave `SESSION_DOMAIN` unset unless the app must share sessions across
subdomains. The session table is installed by the normal migrations. After
updating the app, rebuild and restart it:

```bash
docker compose up -d --build
```

The default session lifetime is two hours of inactivity. If a mobile browser restores an old form after a long pause, reload the page before submitting; the stale CSRF token cannot be reused.

## 6. Keep the service available after restarts

Docker containers use `restart: unless-stopped`, and Docker should be enabled at VM startup. Tailscale Funnel also needs the VM's Tailscale daemon and network connection to be available.

For service availability after a power outage or reboot:

1. In Proxmox, enable **Start at boot** for the Ubuntu VM and set an appropriate startup order/delay.
2. In Ubuntu, verify Docker and Tailscale start automatically:

   ```bash
   sudo systemctl is-enabled docker
   sudo systemctl is-enabled tailscaled
   sudo tailscale status
   sudo tailscale funnel status
   sudo docker compose ps
   ```

3. Keep the Proxmox host powered on and connected to the internet. A VM restart policy cannot recover a powered-off host or an internet outage.
4. After a planned reboot, confirm the public Funnel URL loads and both Compose services are running.

These settings improve automatic recovery; they do not provide a formal 24/7 uptime guarantee. Backups and a separate monitoring/alerting check are still needed.

The app should remain behind HTTPS and no uploaded code should be served from the public directory.
