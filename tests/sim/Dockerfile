# A replica of the parts of Unraid that the plugin touches: the original web
# interface, plugin manager and notification scripts, without the closed emhttpd.
FROM ubuntu:24.04
RUN apt-get update -q && DEBIAN_FRONTEND=noninteractive apt-get install -yq --no-install-recommends \
    nginx php8.3-fpm php8.3-cli php8.3-curl php8.3-mbstring php8.3-xml curl wget ca-certificates bsdextrautils procps gawk faketime >/dev/null
COPY webgui/emhttp /usr/local/emhttp
COPY webgui/sbin/update_cron webgui/sbin/emhttp_event /usr/local/sbin/
COPY sim/ /sim/
RUN bash /sim/setup.sh
CMD ["bash", "/sim/start.sh"]
