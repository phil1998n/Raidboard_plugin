#!/bin/bash
# Plays fcm.googleapis.com inside the replica. The answer comes from /tmp/push/status.
mkdir -p /tmp/push && cd /tmp/push && echo 201 > status
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout key.pem -out cert.pem -days 30 \
  -subj /CN=fcm.googleapis.com -addext subjectAltName=DNS:fcm.googleapis.com 2>/dev/null
cp cert.pem /usr/local/share/ca-certificates/sim.crt; update-ca-certificates >/dev/null 2>&1
echo '127.0.0.1 fcm.googleapis.com' >> /etc/hosts
cat > /etc/nginx/push.conf <<'L'
server {
  listen 443 ssl;
  ssl_certificate /tmp/push/cert.pem; ssl_certificate_key /tmp/push/key.pem;
  location / { include fastcgi_params; fastcgi_param SCRIPT_NAME /login.php; fastcgi_param SCRIPT_FILENAME /sim/receiver.php; fastcgi_pass unix:/run/php/fpm.sock; }
}
L
grep -q push.conf /etc/nginx/nginx.conf || sed -i 's#^  access_log off;#&\n  include /etc/nginx/push.conf;#' /etc/nginx/nginx.conf
nginx -s reload; sleep 0.5
