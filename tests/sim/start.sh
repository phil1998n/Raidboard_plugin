#!/bin/bash
/usr/local/emhttp/webGui/scripts/notify smtp-init
php-fpm8.3 -R
exec nginx -g 'daemon off;'
