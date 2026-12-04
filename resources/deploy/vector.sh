# Vector only earns its keep on an edge: it ships the `ip=/bytes=/video=` lines the vod nginx
# writes into the bandwidth pipeline, and nothing else. On a worker the deploy removes it,
# including one a previous deploy left running. The API decides by leaving VECTOR_RUN_ARGS empty.
# Unless a proxy of this environment shares the host: the Vector is its edge's.

if [ -z "$VECTOR_RUN_ARGS" ]; then
    if docker ps -a --format '{{.Names}}' | grep -qE "^${VECTOR_CONTAINER%_vector}_proxy_[0-9]+$"; then
        echo "=== Vector kept: a proxy on this host ships its logs with it ==="
    else
        echo "=== Vector not needed on this node — removing any leftover ==="
        docker rm -f "$VECTOR_CONTAINER" 2>/dev/null || true
    fi
else
    echo "=== Writing Vector config ==="
    printf '%s' "$VECTOR_CONFIG" > "$WORKDIR/config/vector.yaml"

    echo "=== Deploying Vector ==="
    pull_image "$VECTOR_IMAGE"
    docker rm -f "$VECTOR_CONTAINER" 2>/dev/null || true
    run_container "$VECTOR_RUN_ARGS"
fi
