#!/usr/bin/env bash
set -euo pipefail
umask 077

data_dir='' host_data_dir='' platform='' ip='' https_port=443 work='' server_name='OSPOS shop server'

# Stop with a readable certificate setup error.
fail() {
    printf 'Error: %s\n' "$1" >&2
    exit 1
}

# Check a private IPv4 address with a usable host octet.
valid_ip() {
    local part number
    local -a octets=()
    [[ $1 =~ ^[0-9]+[.][0-9]+[.][0-9]+[.][0-9]+$ ]] || return 1
    IFS=. read -r -a octets <<< "$1"
    (( ${#octets[@]} == 4 )) || return 1
    for part in "${octets[@]}"; do
        [[ $part =~ ^(0|[1-9][0-9]{0,2})$ ]] || return 1
        number=$((10#$part))
        (( number <= 255 )) || return 1
    done
    (( 10#${octets[3]} != 0 && 10#${octets[3]} != 255 )) || return 1
    (( 10#${octets[0]} == 10 )) && return 0
    (( 10#${octets[0]} == 172 && 10#${octets[1]} >= 16 && 10#${octets[1]} <= 31 )) && return 0
    (( 10#${octets[0]} == 192 && 10#${octets[1]} == 168 ))
}

# Parse the certificate generator options.
parse_args() {
    while (( $# > 0 )); do
        case $1 in
            --data-directory) (( $# >= 2 )) || fail '--data-directory needs a directory.'; data_dir=$2; shift 2 ;;
            --host-data-directory) (( $# >= 2 )) || fail '--host-data-directory needs a directory.'; host_data_dir=$2; shift 2 ;;
            --platform) (( $# >= 2 )) || fail '--platform needs linux or windows.'; platform=$2; shift 2 ;;
            --ip) (( $# >= 2 )) || fail '--ip needs an IPv4 address.'; ip=$2; shift 2 ;;
            --https-port) (( $# >= 2 )) || fail '--https-port needs a port.'; https_port=$2; shift 2 ;;
            --help|-h)
                printf 'Usage: certificate.sh --data-directory <path> --host-data-directory <path> --platform <linux|windows> --ip <private IPv4> [--https-port <port>]\n'
                exit 0
                ;;
            *) fail "Unknown option: $1" ;;
        esac
    done
    [[ -n $data_dir && -n $host_data_dir && -n $ip ]] || fail 'Data directory, host data directory, and IP are required.'
    [[ $platform == linux || $platform == windows ]] || fail '--platform must be linux or windows.'
    valid_ip "$ip" || fail 'The shop IP must be private IPv4, without leading zeros, and must not end in .0 or .255.'
    [[ $https_port =~ ^[0-9]{1,5}$ ]] || fail 'HTTPS port must be a number from 1 to 65535.'
    https_port=$((10#$https_port))
    (( https_port >= 1 && https_port <= 65535 )) || fail 'HTTPS port must be a number from 1 to 65535.'
}

# Limit a file or folder to its owner. Windows folders are protected by icacls before this script runs, and their mounts may not support chmod.
protect() {
    chmod "$@" 2>/dev/null || [[ $platform == windows ]]
}

# Hash the public key from a private key or certificate.
public_hash() {
    if [[ $2 == key ]]; then
        openssl pkey -in "$1" -passin pass: -pubout -outform DER 2>/dev/null
    else
        openssl x509 -in "$1" -pubkey -noout 2>/dev/null | openssl pkey -pubin -outform DER 2>/dev/null
    fi | openssl dgst -sha256 | awk '{print $NF}'
}

# Create and atomically publish a complete root CA folder.
create_root() {
    local stage today
    stage=$(mktemp -d "$private_dir/.root-stage.XXXXXX") || fail 'Could not create a temporary root certificate folder.'
    work=$stage
    protect 700 "$stage" || fail 'Could not protect the temporary root certificate folder.'
    today=$(date -u '+%Y-%m-%d')
    cat > "$stage/root.cnf" <<EOF
[req]
distinguished_name = subject
x509_extensions = root_ca
prompt = no
[subject]
CN = OSPOS shop root $today
[root_ca]
basicConstraints = critical,CA:TRUE,pathlen:0
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
nameConstraints = critical,permitted;IP:10.0.0.0/255.0.0.0,permitted;IP:172.16.0.0/255.240.0.0,permitted;IP:192.168.0.0/255.255.0.0,permitted;DNS:ospos.invalid
EOF
    openssl ecparam -name prime256v1 -genkey -noout -out "$stage/root.key" || fail 'Could not create the root private key.'
    protect 600 "$stage/root.key" || fail 'Could not protect the root private key.'
    openssl req -new -x509 -sha256 -key "$stage/root.key" -days 3650 -config "$stage/root.cnf" -extensions root_ca -out "$stage/root.crt" \
        || fail 'Could not create the root certificate.'
    protect 600 "$stage/root.crt" || fail 'Could not protect the root certificate.'
    rm -f -- "$stage/root.cnf"
    [[ ! -e $root_dir && ! -L $root_dir ]] || fail 'The root folder appeared while it was being created; nothing was replaced.'
    mv -- "$stage" "$root_dir" || fail 'Could not publish the complete root certificate folder.'
    work=''
}

# Write a public certificate or metadata file by renaming a temporary sibling.
atomic_copy() {
    local source=$1 target=$2 mode=$3 temporary
    temporary=$(mktemp "$(dirname -- "$target")/.$(basename -- "$target").XXXXXX") || fail "Could not stage $(basename -- "$target")."
    if ! cp -- "$source" "$temporary" || ! protect "$mode" "$temporary"; then
        rm -f -- "$temporary"
        fail "Could not write $(basename -- "$target")."
    fi
    mv -f -- "$temporary" "$target" || fail "Could not publish $(basename -- "$target")."
}

# Read the expiry date and hash of a certificate into until and cert_hash.
read_certificate_details() {
    local end_date
    end_date=$(openssl x509 -in "$1" -noout -enddate) || fail 'Could not read the server certificate end date.'
    until=$(date -u -d "${end_date#notAfter=}" '+%Y-%m-%d') || fail 'Could not read the server certificate end date.'
    cert_hash=$(openssl dgst -sha256 "$1" | awk '{print $NF}')
}

# Write the address, expiry date, and server certificate hash to a temporary file in the work folder.
stage_certificate_config() {
    printf 'CERTIFICATE_IP=%s\nCERTIFICATE_UNTIL=%s\nCERTIFICATE_SHA256=%s\n' "$ip" "$until" "$cert_hash" > "$work/certificate.conf" \
        || fail 'Could not write certificate settings.'
    protect 600 "$work/certificate.conf" || fail 'Could not protect certificate settings.'
}

# Check that the server certificate has the name that Windows accepts.
server_name_is_current() {
    [[ $(openssl x509 -in "$server_cert" -noout -subject -nameopt RFC2253 2>/dev/null) == "subject=O=$server_name" ]]
}

# Sign and strictly verify a server certificate before replacing the old certificate.
create_server_certificate() {
    local root_date root_epoch now_epoch days serial
    work=$(mktemp -d "$private_dir/.server-cert.XXXXXX") || fail 'Could not create a temporary server certificate folder.'
    protect 700 "$work" || fail 'Could not protect the temporary server certificate folder.'
    # No CN here: Windows checks a CN against the DNS limit in the root certificate and refuses it.
    cat > "$work/request.cnf" <<EOF
[req]
distinguished_name = subject
prompt = no
[subject]
O = $server_name
EOF
    cat > "$work/server.cnf" <<EOF
[server_certificate]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
extendedKeyUsage = serverAuth
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid,issuer
subjectAltName = IP:$ip
EOF
    openssl req -new -sha256 -key "$server_key" -config "$work/request.cnf" -out "$work/server.csr" \
        || fail 'Could not create a server certificate request.'
    root_date=$(openssl x509 -in "$root_cert" -noout -enddate)
    root_date=${root_date#notAfter=}
    root_epoch=$(date -u -d "$root_date" '+%s') || fail 'Could not read the root certificate end date.'
    now_epoch=$(date -u '+%s')
    days=$(((root_epoch - now_epoch) / 86400 - 1))
    (( days <= 3650 )) || days=3650
    (( days > 0 )) || fail 'The root certificate is too close to expiry to sign a server certificate.'
    serial=$(openssl rand -hex 16) || fail 'Could not create a random serial number.'
    [[ $serial =~ ^[0-9a-fA-F]{32}$ ]] || fail 'OpenSSL returned an invalid serial number.'
    openssl x509 -req -sha256 -in "$work/server.csr" -CA "$root_cert" -CAkey "$root_key" \
        -set_serial "0x$serial" -days "$days" -extfile "$work/server.cnf" -extensions server_certificate -out "$work/server.crt" \
        || fail 'Could not sign the server certificate.'
    openssl verify -x509_strict -verify_ip "$ip" -CAfile "$root_cert" -purpose sslserver "$work/server.crt" >/dev/null \
        || fail 'The server certificate did not pass strict address and TLS verification.'
    protect 600 "$work/server.crt" || fail 'Could not protect the server certificate.'
    # Prepare everything first, so a failure leaves the old certificate and its settings together.
    read_certificate_details "$work/server.crt"
    stage_certificate_config
    if [[ -e $server_cert ]]; then
        cp -p -- "$server_cert" "$work/old.crt" || fail 'Could not keep a copy of the old server certificate.'
    fi
    mv -f -- "$work/server.crt" "$server_cert" || fail 'Could not publish the server certificate.'
    if ! mv -f -- "$work/certificate.conf" "$certificate_config"; then
        [[ ! -e $work/old.crt ]] || mv -f -- "$work/old.crt" "$server_cert" || true
        fail 'Could not publish certificate settings.'
    fi
    rm -rf -- "$work"
    work=''
}

# Read previous metadata without executing its contents.
read_old_address() {
    local line
    old_ip=''
    [[ -f $certificate_config ]] || return 0
    while IFS= read -r line || [[ -n $line ]]; do
        case $line in CERTIFICATE_IP=*) old_ip=${line#CERTIFICATE_IP=} ;; esac
    done < "$certificate_config"
}

# Print the public root path, fingerprints, expiry, and next step.
print_result() {
    local until=$1 certificate_changed=$2 files_changed=$3 url root_path sha256 sha1
    url="https://$ip"
    (( https_port == 443 )) || url="$url:$https_port"
    url="$url/"
    if [[ $platform == windows ]]; then
        root_path="${host_data_dir%\\}\\https\\ospos-shop-root.crt"
    else
        root_path="${host_data_dir%/}/https/ospos-shop-root.crt"
    fi
    sha256=$(openssl x509 -in "$root_cert" -noout -fingerprint -sha256 | sed 's/^[^=]*=//')
    sha1=$(openssl x509 -in "$root_cert" -noout -fingerprint -sha1 | sed 's/^[^=]*=//')
    if (( certificate_changed == 1 )); then
        printf 'Created or renewed the HTTPS certificate for %s.\n' "$ip"
    elif (( files_changed == 1 )); then
        printf 'The HTTPS certificate for %s is still valid; local certificate metadata or its public copy was refreshed.\n' "$ip"
    else
        printf 'The HTTPS certificate for %s is still valid; no certificate files were changed.\n' "$ip"
    fi
    printf 'Public root certificate: %s\nSHA-256 fingerprint: %s\n' "$root_path" "$sha256"
    # PowerShell shows the thumbprint without colons.
    if [[ $platform == windows ]]; then printf 'Thumbprint (SHA-1): %s\n' "${sha1//:/}"
    else printf 'SHA-1 fingerprint: %s\n' "$sha1"; fi
    printf 'Server certificate ends: %s\nShop address: %s\n' "$until" "$url"
    printf 'Copy only ospos-shop-root.crt to the other PCs. Everything under https/private stays on this PC.\n'
    printf 'Next step: ./shop start\n'
}

# Create or renew certificates while preserving every existing key.
main() {
    local root_material=0 server_material=0 old_ip='' changed=0 certificate_changed=0 root_hash key_hash cert_hash until
    parse_args "$@"
    [[ -d $data_dir && ! -L $data_dir ]] || fail "Client data directory does not exist: $host_data_dir"
    https_dir="$data_dir/https"
    private_dir="$https_dir/private"
    root_dir="$private_dir/root"
    server_dir="$private_dir/server"
    root_key="$root_dir/root.key"
    root_cert="$root_dir/root.crt"
    server_key="$server_dir/server.key"
    server_cert="$server_dir/server.crt"
    public_root="$https_dir/ospos-shop-root.crt"
    certificate_config="$https_dir/certificate.conf"
    [[ ! -L $https_dir ]] || fail 'The HTTPS folder is a symbolic link. Nothing was changed.'
    if [[ -e $root_dir || -L $root_dir || -e $root_key || -L $root_key || -e $root_cert || -L $root_cert ]]; then root_material=1; fi
    if [[ -e $server_key || -L $server_key || -e $server_cert || -L $server_cert ]]; then server_material=1; fi
    if (( root_material == 0 )) && { (( server_material == 1 )) || [[ -e $public_root || -L $public_root || -e $certificate_config || -L $certificate_config ]] \
        || compgen -G "$private_dir/.root-stage.*" >/dev/null; }; then
        fail 'HTTPS files exist without a complete root CA. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
    fi
    [[ ! -L $private_dir ]] || fail 'The HTTPS private folder is a symbolic link. Nothing was changed.'
    if [[ ! -d $private_dir ]]; then
        mkdir -p -- "$private_dir" || fail 'Could not create the private HTTPS folder.'
        protect 700 "$private_dir" || fail 'Could not protect the private HTTPS folder.'
    fi
    if (( root_material == 0 )); then
        protect 700 "$private_dir" || fail 'Could not protect the private HTTPS folder.'
        create_root
        changed=1
        certificate_changed=1
    else
        [[ -d $root_dir && ! -L $root_dir && -f $root_key && ! -L $root_key && -f $root_cert && ! -L $root_cert ]] \
            || fail 'The root key or certificate is missing. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
        [[ -r $root_key && -r $root_cert ]] \
            || fail 'The root key or certificate cannot be read. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
        openssl pkey -in "$root_key" -passin pass: -noout >/dev/null 2>&1 \
            || fail 'The root private key cannot be read. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
        openssl x509 -in "$root_cert" -noout >/dev/null 2>&1 \
            || fail 'The root certificate cannot be read. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
        root_hash=$(public_hash "$root_cert" cert)
        key_hash=$(public_hash "$root_key" key)
        [[ $root_hash == "$key_hash" ]] \
            || fail 'The root key and certificate are not a pair. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
        openssl x509 -in "$root_cert" -checkend 0 -noout >/dev/null 2>&1 \
            || fail 'The root certificate has expired. Nothing was changed. Move the https folder away by hand to start over; every PC must then trust a new root.'
    fi
    openssl verify -x509_strict -CAfile "$root_cert" -purpose any "$root_cert" >/dev/null \
        || fail 'The root certificate failed strict CA verification. Nothing was changed.'
    [[ ! -L $server_dir ]] || fail 'The private server certificate folder is a symbolic link. Nothing was changed.'
    if [[ -e $server_key || -L $server_key ]]; then
        [[ -f $server_key && ! -L $server_key && -r $server_key ]] \
            || fail 'The server private key cannot be read. Nothing was changed. Move the https folder away by hand to start over.'
        openssl pkey -in "$server_key" -passin pass: -noout >/dev/null 2>&1 \
            || fail 'The server private key cannot be read. Nothing was changed. Move the https folder away by hand to start over.'
    else
        [[ ! -e $server_cert && ! -L $server_cert ]] \
            || fail 'The server certificate exists without its private key. Nothing was changed. Move the https folder away by hand to start over.'
    fi
    if [[ ! -d $server_dir ]]; then
        mkdir -p -- "$server_dir" || fail 'Could not create the private server certificate folder.'
    fi
    protect 700 "$private_dir" "$root_dir" || fail 'Could not protect the private HTTPS folders.'
    protect 600 "$root_key" "$root_cert" || fail 'Could not protect the root key and certificate.'
    protect 700 "$server_dir" || fail 'Could not protect the private server certificate folder.'
    if [[ ! -e $server_key && ! -L $server_key ]]; then
        work=$(mktemp -d "$private_dir/.server-key.XXXXXX") || fail 'Could not create a temporary server key folder.'
        openssl ecparam -name prime256v1 -genkey -noout -out "$work/server.key" || fail 'Could not create the server private key.'
        mv -- "$work/server.key" "$server_key" || fail 'Could not publish the server private key.'
        rmdir -- "$work"
        work=''
        changed=1
    fi
    protect 600 "$server_key" || fail 'Could not protect the server private key.'
    read_old_address
    key_hash=$(public_hash "$server_key" key) || fail 'The server private key cannot be read.'
    cert_hash=''
    if [[ -f $server_cert && ! -L $server_cert && -r $server_cert ]]; then
        cert_hash=$(public_hash "$server_cert" cert 2>/dev/null || true)
    fi
    if [[ $key_hash != "$cert_hash" ]] || ! openssl verify -x509_strict -verify_ip "$ip" -CAfile "$root_cert" -purpose sslserver "$server_cert" >/dev/null 2>&1 \
        || ! server_name_is_current; then
        create_server_certificate
        changed=1
        certificate_changed=1
    fi
    if [[ ! -f $public_root ]] || ! cmp -s -- "$root_cert" "$public_root"; then
        atomic_copy "$root_cert" "$public_root" 644
        changed=1
    fi
    read_certificate_details "$server_cert"
    if [[ ! -f $certificate_config ]] || ! grep -Fxq "CERTIFICATE_IP=$ip" "$certificate_config" \
        || ! grep -Fxq "CERTIFICATE_UNTIL=$until" "$certificate_config" \
        || ! grep -Fxq "CERTIFICATE_SHA256=$cert_hash" "$certificate_config"; then
        work=$(mktemp -d "$private_dir/.server-cert.XXXXXX") || fail 'Could not create temporary certificate settings.'
        stage_certificate_config
        mv -f -- "$work/certificate.conf" "$certificate_config" || fail 'Could not publish certificate settings.'
        rmdir -- "$work"
        work=''
        changed=1
    fi
    if [[ -n $old_ip && $old_ip != "$ip" ]]; then
        printf 'The shop address changed from %s to %s. The other PCs do not need to trust anything new; they only need to use the new address.\n' "$old_ip" "$ip"
    fi
    print_result "$until" "$certificate_changed" "$changed"
}

# Remove temporary certificate requests when the command exits.
cleanup() {
    [[ -z $work ]] || rm -rf -- "$work"
}

trap cleanup EXIT
main "$@"
