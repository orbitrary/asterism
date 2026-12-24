# Serve Asterism with Apache or Nginx

Use one HTTPS origin on a Linux host. The examples terminate TLS at the
web server and pass requests to a dedicated PHP-FPM pool. Replace
`gateway.example.org`, the certificate and log paths, the socket and
`/srv/asterism/release` with the values for your installation. Use a
separate hostname if the rest of your site lives under a URL prefix.
Asterism expects its routes at the root of the origin.

## Install on a new host

1. Enable PHP 8.4.1 or later with LDAP, OpenSSL and Sodium in the CLI and
   PHP-FPM. Use the same application account and settings for both.
   Give the web server access to the pool's Unix socket and static assets.
2. Extract the production archive into an empty directory. Use the directory
   containing `composer.json`, `vendor/` and `public/` as the release root.
   For a source checkout, [install production dependencies](operations.md#install-a-release)
   with Composer. Only `public/` belongs under the web root.
3. Give the application account write access to `var/` on a local filesystem.
   Keep the code, `vendor/`, configuration and environment files read-only
   for that account. Restrict access to `var/` and keep backups outside
   the web root.
4. Set an independent random `APP_SECRET` in your secret manager. Set these
   values in the environment of both processes or a private `.env.local`.

   ```dotenv
   APP_ENV=prod
   APP_DEBUG=0
   DEFAULT_URI=https://gateway.example.org
   ASTERISM_CONFIG=asterism.local.yaml
   ASTERISM_UPDATE_CHANNEL=stable
   ```

   A nonempty `DEFAULT_URI` overrides [`settings.public_url`](configuration.md#public-origin).
   Choose the [update channel](configuration.md#release-notifications) explicitly.
   The channel is independent of `APP_ENV`. The source `.env` selects `dev`.
5. Create `config/asterism.local.yaml` for a [local account](configuration.md#create-a-local-profile)
   or [external login](authentication.md#set-up-the-gateway). The documentation
   examples are in the source repository. Enable the [vault](storage.md#configure)
   for OAuth, confirmations or personal credentials. Supply the same key ring to both processes.
6. Run `php bin/console asterism:validate` and `php bin/console asterism:doctor`
   as the application account. Check the [expected results](operations.md#verify-the-deployment).
   During an upgrade, move the vault before running the first doctor check
   in the new release.

## Web server settings

Choose one example. Keep the application account separate from the web
server account. The examples record only time, method, status and duration
in access logs. Check inherited logs, error logs, proxies and monitoring
separately. Exclude query strings, cookies, credentials and request bodies.
Disable shared response caching for application routes. If another proxy
terminates TLS, configure trusted proxies and headers for that topology
before testing the [public origin](configuration.md#public-origin).

### Nginx

Place this block inside `http` with the distribution's MIME types loaded.
Only static assets bypass the [Symfony front controller](https://symfony.com/doc/current/setup/web_server_configuration.html#nginx).
The [FastCGI parameters](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_param)
must preserve the HTTPS host, port and query string. Check the contents
of your distribution's `fastcgi_params` before adding duplicate parameters.

```nginx
log_format asterism '$time_iso8601 $request_method $status $request_time';

server {
    listen 443 ssl;
    server_name gateway.example.org;
    ssl_certificate /etc/asterism/tls/fullchain.pem;
    ssl_certificate_key /etc/asterism/tls/privkey.pem;
    root /srv/asterism/release/public;
    access_log /var/log/nginx/asterism-access.log asterism;

    location ~ ^/assets/([A-Za-z0-9._-]+\.(css|png|svg|webp)|fonts/[A-Za-z0-9._-]+\.woff2)$ {
        try_files $uri =404;
    }

    location / {
        rewrite ^ /index.php last;
    }

    location = /index.php {
        internal;
        include /etc/nginx/fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization if_not_empty;
        fastcgi_pass unix:/run/php/asterism.sock;
        fastcgi_buffering off;
    }
}
```

Keep `if_not_empty` on the authorization parameter. An empty header can
cause Asterism to reject public OAuth client registration with HTTP 400.
Run `nginx -t` before reloading the service.

### Apache 2.4

Enable `mod_ssl`, `mod_dir`, `mod_authz_core`, `mod_proxy`,
`mod_proxy_fcgi`, `mod_mime` and `mod_log_config`. Use a listener on
port 443. [CGIPassAuth](https://httpd.apache.org/docs/2.4/mod/core.html#cgipassauth)
passes the caller's bearer header to PHP.
[FallbackResource](https://httpd.apache.org/docs/2.4/mod/mod_dir.html#fallbackresource)
sends application routes to `index.php`. Scope the PHP handler to that file.

```apache
<VirtualHost *:443>
    ServerName gateway.example.org
    SSLEngine on
    SSLCertificateFile /etc/asterism/tls/fullchain.pem
    SSLCertificateKeyFile /etc/asterism/tls/privkey.pem
    DocumentRoot /srv/asterism/release/public
    CustomLog /var/log/apache2/asterism-access.log "%t %m %>s %D"

    <Directory /srv/asterism/release/public>
        Options None
        AllowOverride None
        Require all granted
        DirectoryIndex index.php
        FallbackResource /index.php
        CGIPassAuth On

        <Files "index.php">
            SetHandler "proxy:unix:/run/php/asterism.sock|fcgi://localhost/"
        </Files>
    </Directory>
</VirtualHost>
```

Run `apachectl configtest` or the distribution's equivalent before reloading.

## Check the active site

Check the public probes and expect HTTP 401 for anonymous OpenAPI access.

```sh
base=https://gateway.example.org
curl --fail "$base/healthz"
curl --fail "$base/readyz"
curl -sS -o /dev/null -w '%{http_code}\n' "$base/openapi.json"
```

Then use a dedicated test account. This Bash example reads a local key
without putting the value in command arguments. Keep shell tracing off.

```bash
read -rs -p 'Test API key ' key
printf 'Authorization: Bearer %s\n' "$key" |
    curl --fail --header @- "$base/openapi.json?mode=compact"
unset key
```

Check for the expected gateway tools. A successful readiness probe alone
does not verify authentication or header forwarding. With OAuth enabled,
check that `/.well-known/oauth-authorization-server` reports the correct
issuer. Use the [integration checklist](acceptance.md) for client sign-in.

Local HTTPS checks used Apache 2.4.66 and Nginx 1.28.3
on loopback with PHP-FPM 8.6.1 and synthetic accounts. Checks covered the
status page, CSS, probes, credential form, OAuth metadata and registration,
anonymous rejection, both OpenAPI modes, `POST /api/list` and MCP discovery.
The checks used a local test certificate and no external identity provider.

## Update, migrate and roll back

1. Prepare a separate release directory. Keep the old release available.
   Follow the [upgrade checks](operations.md#prepare-an-upgrade) to verify
   vault compatibility and review the effect of existing wildcard selectors.
2. Restore local settings and includes to the candidate. Keep its caches
   separate. Run `asterism:validate` before switching. For YAML-only changes
   follow the [configuration rollout](operations.md#publish-configuration-through-semaphore).
3. Drain requests and pause console writes. [Back up](operations.md#back-up-and-restore)
   the vault and configuration. Store the key ring separately. Follow the
   [release switch](operations.md#switch-code-releases) to move the real
   `var/data/` directory on the same filesystem. Avoid symlinks.
4. Verify the records and run the local checks. Update the server paths,
   check the configuration, restart PHP-FPM and reload the web server.
   Repeat the site checks before opening traffic.
5. For rollback, stop writes again and confirm that the previous release
   can read the current data. Move the current vault back, restore the
   previous web root and repeat the checks. If recovery requires a backup,
   [review revocations](storage.md#recovery-and-limits) before restoring access.
