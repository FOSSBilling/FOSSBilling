# HostXify theme for FOSSBilling

Client area (`client/`) and admin panel (`admin/`) themes.

## Install
1. Upload the `hostxify` folder to `<fossbilling>/themes/hostxify` (i.e. `src/themes/hostxify` in the repo). The zip already contains the compiled assets in `*/assets/build`.
2. In the admin panel go to Settings -> Theme and activate `HostXify (Client Area)` and `HostXify (Admin Area)`.
3. Upload your logo in Settings -> Company (light and dark variants).

## Build from source
```
npm install
npm run build-hostxify
```
Design tokens live at the end of `client/assets/scss/hostxify.scss` and `admin/assets/scss/fossbilling.scss`.
