# The edge's config from outside its image (App\Services\EdgeConfigService): the domains it serves
# with their certificates, and the peers it shares its cache with. Run by the proxy deploy before
# it starts the edge, and on its own over SSH whenever a certificate, a domain or the fleet
# changes — that run reloads the edge, and a reload keeps every connection it has.
#
# EDGE_FILES carries one file per line: its path under the directory, then its contents in base64.

write_edge_config() {
    local dir="$WORKDIR/edge" path data rel keep=" "

    mkdir -p "$dir/certs"
    # The private keys live here. nginx's master reads them as root inside the container, so
    # nobody on the host but the deploy user and root needs to.
    chmod 700 "$dir" "$dir/certs"

    # What the edge runs on now, put back should the new files not all be written (a full disk)
    # or nginx refuse them: left in place, they would be what the edge fails to start on after
    # its next restart. Without a copy there is nothing to go back to, so nothing is written.
    rm -rf "$dir/.previous"
    mkdir -p "$dir/.previous/certs"
    for path in "$dir"/*.conf "$dir"/certs/*; do
        [ -e "$path" ] || continue
        cp -p "$path" "$dir/.previous/${path#"$dir/"}" \
            || { echo "Could not keep a copy of the edge config; nothing was changed"; exit 1; }
    done

    # Each file replaced whole by a rename, never rewritten in place: a reload that ran between
    # the two would load half a certificate. The directory itself stays, because it is what the
    # running edge has mounted — a new one would be invisible to it.
    while read -r path data; do
        [ -n "$path" ] || continue
        { printf '%s' "$data" | base64 -d > "$dir/$path.tmp" && chmod 600 "$dir/$path.tmp" && mv -f "$dir/$path.tmp" "$dir/$path"; } \
            || { rm -f "$dir/$path.tmp"; restore_edge_config; echo "Could not write $path; the previous edge config is back in place"; exit 1; }
        keep="$keep$path "
    done <<< "$EDGE_FILES"

    # What a removed domain leaves behind. Left in place it would be harmless to nginx, which only
    # reads what servers.conf names, but it is a private key nothing needs any more.
    for path in "$dir"/certs/*; do
        [ -e "$path" ] || continue
        rel=${path#"$dir/"}
        case "$keep" in *" $rel "*) ;; *) rm -f "$path" ;; esac
    done

    echo "Edge config written: $(printf '%s\n' "$EDGE_FILES" | grep -c '^certs/.*\.crt ') certificate(s)"
}

# Puts back the files write_edge_config found, all of them and nothing else.
restore_edge_config() {
    local dir="$WORKDIR/edge"
    rm -rf "$dir/certs" "$dir"/*.conf
    cp -pR "$dir/.previous/." "$dir/"
    mkdir -p "$dir/certs"
    chmod 700 "$dir" "$dir/certs"
}

# The copy is only for going back: once the new files are in use it holds nothing but what they
# replaced — among it the private key of a domain just deleted, which must not stay on the node.
drop_previous_edge_config() {
    rm -rf "$WORKDIR/edge/.previous"
}

# Reloads a running edge on the files just written. `nginx -t` first: files nginx refuses are
# replaced by the ones it runs on (write_edge_config kept them), so neither this edge nor its next
# start ever loads them.
reload_edge() {
    # Through sudo, which sudo.sh — run before this — has made sure asks no questions: the deploy
    # user may not be in the docker group yet (see common.sh). Empty for root.
    if [ "$($SUDO docker inspect -f '{{.State.Running}}' "$SERVICE_CONTAINER" 2>/dev/null)" != "true" ]; then
        drop_previous_edge_config
        echo "Edge not running — it reads the files when it starts"
        return 0
    fi

    if ! $SUDO docker exec "$SERVICE_CONTAINER" /usr/local/nginx/sbin/nginx -t -q; then
        restore_edge_config
        echo "nginx refused the new edge config; the previous one is back in place"
        exit 1
    fi
    $SUDO docker exec "$SERVICE_CONTAINER" /usr/local/nginx/sbin/nginx -s reload
    drop_previous_edge_config
    echo "Edge reloaded"
}
