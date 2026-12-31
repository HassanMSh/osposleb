# Set up a shop with several registers

This guide sets up one server PC, up to 4 registers, and an office PC on one shop network. It applies to the shop and the restaurant layouts.

For a shop with one PC, use only the [Windows client install](windows-client-install.md). That shop stays closed to the network and needs nothing from this guide.

**Testing status (2026-12-12):** the commands, certificate, sale, and receipt page were tested on Linux. Steps marked **(untested on Windows)** have not been tried on a real Windows PC. Tick them off during the real-PC test (issue #273).

## 1. How it fits together

```text
              Shop network (one LAN, no internet needed to sell)

  Register 1      Register 2  ...  Register 4      Office PC
  receipt printer receipt printer  receipt printer (label printer)
       |               |                |              |
       +---------------+-------+--------+--------------+
                               |
          HTTPS on one port only: 443, or OSPOS_HTTPS_PORT
                               |
                  SERVER PC (fixed IP, Docker)
                  +--------------------------+
                  | OSPOS app, with HTTPS    |
                  |   -> database            |  inside Docker only
                  +--------------------------+
                  data, uploads, backups, private keys
```

| | Server PC | Every other PC |
| --- | --- | --- |
| Runs | Docker, the app, the database, backups | Only Chrome or the OSPOS Till app |
| Address | Fixed IP, for example `192.168.1.10` | Any IP on the same network |
| Open port | The HTTPS port (443 unless `OSPOS_HTTPS_PORT` is set), from the shop network only | None |
| Certificate | Keeps the private keys | Trusts our root certificate, once |
| Login | Its own account, if it is also used for work | One account per PC |
| Printers | Its own, if any | Connected to that PC, because the PC that shows the receipt prints it |
| Must stay on | Yes. If it stops, every register stops | No |

There is no offline mode and no remote access. If the server or the network is down, no register can sell.

## 2. Server checklist

### Prepare the PC and the network

- [ ] Use a PC that can stay on during all opening hours, with Windows 10 or 11 and an NTFS `C:` drive. Connect it by cable, not Wi-Fi.
- [ ] Give it a fixed private IP, in the router (a DHCP reservation) or in Windows. It must start with `10.`, `172.16.` to `172.31.`, or `192.168.`. Write it down. This guide uses `192.168.1.10`.
- [ ] Put the server, registers, and office PC on the same network. Guest Wi-Fi must be a separate network that cannot reach the server. Connect the server to this network only, and turn off its Wi-Fi: the shop answers on every network the server joins, and only the firewall rule limits that.
- [ ] Do not forward any port from the internet router to the server.
- [ ] Set the shop network to Private, so the firewall rule below applies. In PowerShell as administrator, list the networks, then use the right name **(untested on Windows)**:

  ```powershell
  Get-NetConnectionProfile
  Set-NetConnectionProfile -InterfaceAlias 'Ethernet' -NetworkCategory Private
  ```

- [ ] Stop the PC from sleeping. In PowerShell as administrator **(untested on Windows)**:

  ```powershell
  powercfg /change standby-timeout-ac 0
  powercfg /change hibernate-timeout-ac 0
  ```

- [ ] Docker Desktop starts only after someone signs in to the shop's Windows account. After a restart or a power cut, sign in to that account on the server first. Staff then use **Switch user** to their own account; see [Windows accounts](windows-client-install.md#7-windows-accounts).

### Install the shop

- [ ] Follow sections 1 to 3 and 5 of the [Windows client install](windows-client-install.md) and finish with a working shop at `http://localhost/` on the server. Change the admin password before opening the shop to the network.

### Open the shop to the network

- [ ] Open `C:\OSPOS\Client\ospos.conf` and set the server's IP. Add the line if it is not there:

  ```text
  OSPOS_NETWORK_IP='192.168.1.10'
  ```

  The shop answers on HTTPS port 443. Only if another program on the server already uses 443, also add a free port, for example `OSPOS_HTTPS_PORT=8443`. Every 443 in the rest of this guide is then 8443, and every address gets it after the IP: `https://192.168.1.10:8443/`.

- [ ] In Git Bash, from the repository folder, create the certificate, then restart the shop:

  ```bash
  ./shop certificate
  ./shop start
  ./shop check
  ./shop status
  ```

  `./shop certificate` prints the certificate file to copy, its thumbprint, and the address for the other PCs. Write down the thumbprint.
  `./shop status` must say `Network: open to the shop network at https://192.168.1.10/` (with `:8443` before the last `/` when `OSPOS_HTTPS_PORT=8443`). Use that address on the other PCs.

- [ ] Allow the HTTPS port from the shop network. In PowerShell as administrator **(untested on Windows)**, with `443` replaced by your `OSPOS_HTTPS_PORT` if you set one:

  ```powershell
  New-NetFirewallRule -DisplayName 'OSPOS shop HTTPS' -Direction Inbound -Action Allow -Protocol TCP -LocalPort 443 -RemoteAddress LocalSubnet -Profile Private
  ```

- [ ] Docker Desktop may have added its own, wider firewall rules. List them **(untested on Windows)**, and turn off any that allow the Public profile:

  ```powershell
  Get-NetFirewallRule -Direction Inbound -Enabled True -Action Allow | Where-Object DisplayName -like '*Docker*' | Format-Table Name, DisplayName, Profile
  ```

- [ ] Check hourly backup status with `./shop status`, review retention with `./shop backups`, and set up the copy to another drive. Back up only the server; the other PCs hold no shop data.

### What must never be opened

- The database. It has no port outside Docker.
- The plain HTTP port (80, or `OSPOS_HTTP_PORT`). It answers only on the server itself.
- From another PC, check all three in PowerShell **(untested on Windows)**, with `443` replaced by your `OSPOS_HTTPS_PORT` if you set one. Only that port may say `True`:

  ```powershell
  443, 80, 3306 | ForEach-Object { Test-NetConnection 192.168.1.10 -Port $_ | Select-Object RemotePort, TcpTestSucceeded }
  ```

### The private keys

- They are in `C:\OSPOS\Client\https\private` and must never leave the server. Do not copy, email, or back up that folder.
- They are not in the shop backups or in the `secrets` folder.
- Only `C:\OSPOS\Client\https\ospos-shop-root.crt` is for the other PCs. It holds no key.
- If the server PC is lost or replaced, the new server makes a new root certificate, and every PC must trust that one.

## 3. Checklist for every other PC

1. [ ] Connect the PC to the shop network.
2. [ ] Copy `ospos-shop-root.crt` from the server with a USB stick.
3. [ ] Check that it is the right file. In PowerShell, this must show the thumbprint you wrote down **(untested on Windows)**. Stop if it differs:

   ```powershell
   (Get-PfxCertificate -FilePath 'E:\ospos-shop-root.crt').Thumbprint
   ```

4. [ ] Trust it for every Windows user of this PC. In PowerShell as administrator **(untested on Windows)**:

   ```powershell
   Import-Certificate -FilePath 'E:\ospos-shop-root.crt' -CertStoreLocation Cert:\LocalMachine\Root
   ```

5. [ ] Close every Chrome window, open Chrome, and go to the address `./shop status` shows, for example `https://192.168.1.10/`. The login page must open with no warning. Never click past a certificate warning; see section 6.
6. [ ] Install the [OSPOS Till app](desktop-app.md) and enter the same address, for example `https://192.168.1.10/`, as the shop address. Use an installer built after this guide was added; older ones stay on "Waiting for the shop" with an HTTPS address. To use the Chrome shortcuts instead, put this address in place of `http://localhost/`.
7. [ ] Connect and install this PC's printers, then choose them in the app's Printer settings.
8. [ ] Create a standard Windows account for staff, as in [Windows accounts](windows-client-install.md#7-windows-accounts), and do steps 6 and 7 again in it.
9. [ ] Log in with this PC's own account, complete a small sale, and print its receipt **(untested on Windows)**. Then return the sale.

The server PC can keep using `http://localhost/`. To use the `https://` address there too, trust the certificate on it the same way.

## 4. Accounts

- Give each person their own account, and use an account on one PC at a time.
- Drawer cash is counted per account. Two PCs on one account mix their cash, so a missing amount cannot be traced to a drawer.
- If two cashiers share a register in one day, their two figures add up to that drawer.
- The app warns when an account is open on another PC. Continue signs out the other PC, and a sale not finished there is lost, so finish or hold it first. Cancel leaves it as it was. The Sales Dashboard and printed daily sales show today's cash by account. See [Accounts and cash per account](operations-runbook.md#accounts-and-cash-per-account).

## 5. Daily use

- **Morning:** start the server first and sign in to the shop's Windows account. Wait until the shop opens there, switch to the staff account, then start the other PCs.
- **During the day:** do not restart, update, or shut down the server while anyone is selling.
- **Evening:** finish or suspend every sale, close the registers, and stop the server last. Hourly backups run from 08:00 through 23:00 Beirut time by default, only while the server is on and the shop's Windows account is signed in. Switching to the staff account keeps it signed in.
- **Updates:** stop sales on every PC, then run `./shop update` on the server. The other PCs need nothing.

## 6. When something goes wrong

| What you see | What to do |
| --- | --- |
| No PC can open the shop | On the server, check that it is on, signed in, and Docker Desktop is running. Run `./shop status`, then `./shop start`. |
| The server works at `http://localhost/`, but no other PC does | Run `./shop check` on the server. Check that its IP has not changed, then the network cable, the Private network setting, and the firewall rule. |
| Only one PC cannot open the shop | Check its cable or Wi-Fi, and that it is not on the guest network. |
| Certificate warning on one PC | Do not continue past it. Check the date and time on that PC, the address you typed, then repeat steps 2 to 5 of section 3. |
| Certificate warning on every PC | The server's IP and certificate may not match. See "The server's IP changed". |
| The Till app stays on "Waiting for the shop" | Open the same address in Chrome on that PC. Chrome shows whether it is the network or the certificate. |
| `./shop start` on Windows warns that HTTPS did not answer, but the other PCs open the shop | The certificate may have the old name. See "A certificate with the old name". |
| `./shop start` asks for `./shop certificate` | The certificate is missing or is for another IP. Run `./shop certificate`, then `./shop start`. |
| `./shop start` says the HTTPS certificate ended | Replace it as described in section 7. Until then, `OSPOS_NETWORK_IP=''` in `ospos.conf` keeps the server selling on its own. |
| On Windows, `./shop certificate` fails with `Permission denied` or says it cannot read a file | The files may be locked by an older version. See "The HTTPS files are locked". |
| `./shop certificate` refuses because a key is missing | It never replaces a key by itself. If the folder cannot be put back, move `C:\OSPOS\Client\https` aside and run it again. Every PC must then trust the new certificate. |

### The server's IP changed

Give the server its old IP back if you can. Then nothing else changes. To keep the new IP:

1. On Windows, run `./shop update` before changing the setting. Versions from before 2026-12-14 lock the HTTPS files when `./shop certificate` runs a second time.
2. Set the new IP in `OSPOS_NETWORK_IP` and run `./shop certificate`, then `./shop start`.
3. On each PC, change the shop address in the Till app or shortcut, keeping `:` and the port after the IP if you set `OSPOS_HTTPS_PORT`. Do not install a certificate again; the PCs already trust the shop.

### A certificate with the old name

Certificates made by the first version of this feature have a name that Windows refuses, so `./shop start` wrongly warns that HTTPS did not answer. Stop sales, then run this on the server:

```bash
./shop update
./shop certificate
./shop start
```

`./shop certificate` makes a new server certificate with the right name **(untested on Windows)**. `./shop start` restarts the shop app to use it, so the registers stop for a short time. No key changes, and the other PCs need nothing new. Running `./shop certificate` again changes nothing.

Keep this order on Windows: `./shop update` brings the version that can run `./shop certificate` again without locking the files. If `./shop update` itself says that the certificate is missing, see the next section.

### The HTTPS files are locked

On Windows, versions from before 2026-12-14 locked the shop's own HTTPS files when `./shop certificate` ran a second time. The keys are still there, but the shop cannot open them. Do not delete or move the `https` folder: every PC would then need a new certificate.

`./shop update` refuses while the files are locked, so get the new version by hand first. Stop sales, then run this in Git Bash from the repository folder, with the branch that `./shop status` shows in place of `develop`:

```bash
git pull --ff-only origin develop
./shop certificate
./shop update
./shop start
```

`./shop certificate` gives the shop's Windows account access to the files again **(untested on the shop's server)**. It changes no key, and the other PCs need nothing new. If it stops with an error, the old certificate is kept: leave the shop running, do not restart or update it, and ask for help.

### A PC is added or replaced

Follow section 3 on the new PC. Nothing changes on the server. Before giving an old PC away, remove the certificate in `certlm.msc`, under Trusted Root Certification Authorities **(untested on Windows)**.

### Close the shop to the network again

1. In `ospos.conf`, set `OSPOS_NETWORK_IP=''`.
2. Run `./shop start`. `./shop status` must say `Network: this computer only`.
3. Remove the firewall rule in PowerShell as administrator: `Remove-NetFirewallRule -DisplayName 'OSPOS shop HTTPS'` **(untested on Windows)**.

The certificate stays on the server, so the shop can be opened again later without visiting each PC.

### After a rollback

If `./shop rollback` returns to a version from before this feature, the shop works only on the server and the command says so. The other PCs work again after the next `./shop update`.

## 7. About the certificate

- It is valid for 10 years. `./shop status` shows the end date, and `./shop check` warns 60 days before it. Once it has ended, `./shop start`, `./shop update` and the other commands that start the app refuse to run, without changing anything, until it is replaced (from 00:00 UTC on the end date). Until then, `OSPOS_NETWORK_IP=''` keeps the server selling on its own. To replace it then, stop sales, move `C:\OSPOS\Client\https` aside, run `./shop certificate` and `./shop start`, and repeat steps 2 to 5 of section 3 on every PC.
- Chrome's limit on certificate lifetime applies only to public certificate authorities, not to [a certificate you install yourself](https://chromium.googlesource.com/chromium/src/+/main/net/docs/certificate_lifetimes.md). Chrome on Windows accepts roots added to the [Windows Trusted Root store](https://chromium.googlesource.com/chromium/src/+/main/net/data/ssl/chrome_root_store/faq.md).
- It can only vouch for private shop addresses, not for websites.
- Phones, tablets, and Macs are not covered. Apple devices do not accept server certificates this long.
