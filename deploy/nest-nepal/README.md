# Aslenix on Nest Nepal

The public site and admin use the same PHP API for application data. The PHP runtime handles MySQL reads and writes, admin sessions, local media, password recovery and enquiry emails to `hr@aslenix.tech`. The admin AI tools still reference the original Supabase Edge Functions.

## Build a release on Windows

From the project root, with Node.js and Python 3 installed, run these PowerShell commands.

```powershell
npm ci
if ($LASTEXITCODE -ne 0) { throw 'Install failed.' }
npm test
if ($LASTEXITCODE -ne 0) { throw 'Tests failed.' }
py -3 .\deploy\nest-nepal\build-release.py
if ($LASTEXITCODE -ne 0) { throw 'Build failed.' }
```

The build creates `Aslenix_NestNepal_Deploy.zip`. Upload it to cPanel Home and run this in the cPanel Terminal.

```bash
zip="$HOME/Aslenix_NestNepal_Deploy.zip"
unzip -tq "$zip" && deploy=$(unzip -p "$zip" deploy.sh) && bash -c "$deploy" -- "$zip"
```

The installer updates the frontend and PHP entry points on the existing Aslenix account. It uses the existing MySQL configuration, admin account, media files, email queue and cPanel web server settings. It checks the public routes before reporting success and prints the backup path.

## Server state and migration sources

Keep a cPanel or MySQL backup separately from Git. The server reads its private configuration and schema from `~/aslenix-mysql/` and keeps uploaded media in `~/aslenix-mysql/media-files/`. The release expects that existing installation. The `migration/` directory contains the original Supabase export, MySQL import and earlier SQL policy source. Those files are for migration work and the release script leaves them out of the deployment ZIP.
