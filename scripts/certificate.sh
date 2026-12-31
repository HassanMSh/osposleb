#!/usr/bin/env bash
set -euo pipefail

script_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
repo_root=$(dirname -- "$script_dir")
data_dir=''
ip=''
https_port=443

# Stop with a readable certificate launcher error.
fail() {
    printf 'Error: %s\n' "$1" >&2
    exit 1
}

# Parse the data folder and network settings passed by ./shop.
parse_args() {
    while (( $# > 0 )); do
        case $1 in
            --data-directory) (( $# >= 2 )) || fail '--data-directory needs a directory.'; data_dir=$2; shift 2 ;;
            --ip) (( $# >= 2 )) || fail '--ip needs an IPv4 address.'; ip=$2; shift 2 ;;
            --https-port) (( $# >= 2 )) || fail '--https-port needs a port.'; https_port=$2; shift 2 ;;
            --help|-h)
                printf 'Usage: scripts/certificate.sh --data-directory <directory> --ip <private IPv4> [--https-port <port>]\n'
                exit 0
                ;;
            *) fail "Unknown option: $1" ;;
        esac
    done
    [[ -n $data_dir && -n $ip ]] || fail 'Data directory and shop IP are required.'
}

# Run the isolated certificate generator in the MariaDB tools image.
main() {
    parse_args "$@"
    [[ -d $data_dir ]] || fail "Client data directory does not exist: $data_dir"
    [[ -f $data_dir/ospos.conf ]] || fail "Client settings do not exist: $data_dir/ospos.conf"
    if [[ $data_dir != /* ]]; then data_dir="$PWD/$data_dir"; fi
    local data_parent data_name
    data_parent=$(CDPATH='' cd -- "$(dirname -- "$data_dir")" && pwd -P) || fail "Cannot use client data directory: $data_dir"
    data_name=$(basename -- "$data_dir")
    docker run --rm --network none --user "$(id -u):$(id -g)" \
        --mount "type=bind,source=$repo_root,target=/work,readonly" \
        --mount "type=bind,source=$data_parent,target=/client-parent" \
        --entrypoint bash mariadb:10.5 \
        /work/scripts/container/certificate.sh \
        --data-directory "/client-parent/$data_name" \
        --host-data-directory "$data_dir" --platform linux --ip "$ip" --https-port "$https_port"
}

main "$@"
