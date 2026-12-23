#!/bin/bash
set -e
ln -sf /usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin /usr/local/sbin/plugin
chmod -R +x /usr/local/emhttp/plugins/*/scripts /usr/local/sbin
printf 'auto_prepend_file=/usr/local/emhttp/webGui/include/local_prepend.php\nshort_open_tag=On\nerror_log=/var/log/phplog\nlog_errors=On\n' \
  | tee /etc/php/8.3/cli/conf.d/99-unraid.ini > /etc/php/8.3/fpm/conf.d/99-unraid.ini
rm -f /etc/php/8.3/*/conf.d/*gettext.ini   # Unraid defines _() itself
ln -sf /usr/share/zoneinfo/Europe/Berlin /etc/localtime
echo "version=\"${UNRAID_VERSION:-7.4.1}\"" > /etc/unraid-version
mkdir -p /boot/config/plugins/dynamix/users /var/log/plugins /tmp/plugins /var/local/emhttp/smart /etc/avahi/services /etc/cron.d /run/php /etc/ssmtp
cp /sim/state/*.ini /var/local/emhttp/
sed -i '/^csrf_token/d; /^regBuildTime/d' /var/local/emhttp/var.ini; printf 'csrf_token="0123456789ABCDEF"\nregBuildTime="1795000000"\n' >> /var/local/emhttp/var.ini
printf 'NGINX_USESSL="yes"\nNGINX_PORT="80"\nNGINX_PORTSSL="443"\nNGINX_DEFAULTURL="https://tower.local"\n' > /var/local/emhttp/nginx.ini
cp /sim/data/ata.txt /var/local/emhttp/smart/disk1; cp /sim/data/ata.txt /var/local/emhttp/smart/parity; cp /sim/data/nvme.txt /var/local/emhttp/smart/cache
# stand-ins for programs of Unraid
cat > /usr/bin/logger <<'L'
#!/bin/bash
echo "$*" >> /var/log/syslog
L
cat > /usr/bin/crontab <<'L'
#!/bin/bash
# crontab -c /etc/cron.d - | -d
if [[ $3 == - ]]; then cat > /etc/cron.d/root; else rm -f /etc/cron.d/root; fi
L
chmod +x /usr/bin/logger /usr/bin/crontab
cat > /etc/php/8.3/fpm/pool.d/www.conf <<'L'
[www]
user = root
group = root
listen = /run/php/fpm.sock
pm = static
pm.max_children = 8
L
cat > /etc/nginx/nginx.conf <<'L'
user root;
events {}
http {
  include /etc/nginx/mime.types;
  access_log off;
  server {
    listen 80;
    root /usr/local/emhttp;
    auth_request /auth-request.php;
    location = /auth-request.php { internal; auth_request off; include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/auth-request.php; fastcgi_pass_request_body off; fastcgi_param CONTENT_LENGTH ""; fastcgi_param REQUEST_METHOD GET; fastcgi_pass unix:/run/php/fpm.sock; }
    location = /sim-login { auth_request off; include fastcgi_params; fastcgi_param SCRIPT_NAME /login.php; fastcgi_param SCRIPT_FILENAME /sim/login.php; fastcgi_pass unix:/run/php/fpm.sock; }
    error_page 401 @401;
    location @401 { return 302 $scheme://$http_host/login; }
    location ~ /\. { return 404; }
    location ~ ^/[A-Z].* { try_files $uri /webGui/template.php$is_args$args; }
    location ~ ^(.+\.php)(.*)$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/fpm.sock; }
  }
}
L
