# Background provisioning with HestiaCP

Enable **Background provisioning** when editing a HestiaCP server in FOSSBilling. Set up a HestiaCP access key with the permissions below before enabling it. The existing synchronous workflow remains available with the stock `billing` profile.

Add the following profile to `/usr/local/hestia/data/api/fossbilling-provisioning` on the HestiaCP server. Create an access key owned by the HestiaCP administrator and grant it both `billing` and `fossbilling-provisioning`. Enter the access key ID and secret in the FOSSBilling server settings. Keep the HestiaCP API restricted to the IP addresses from which FOSSBilling connects.

```sh
ROLE='admin'
COMMANDS='v-list-sys-services,v-list-user-package,v-list-user-ips,v-search-domain-owner,v-list-web-domain,v-list-dns-domain,v-list-mail-domain,v-add-web-domain,v-add-dns-domain,v-add-mail-domain'
```

FOSSBilling retries through its normal cron worker. It keeps the HestiaCP user if domain setup fails and checks the required web, DNS and mail records before creating any missing components. The enabled HestiaCP services and the hosting package's domain limits determine which components are required.

If the user-create response was lost and the username now exists, FOSSBilling leaves the order in failed setup for review. Check the account in HestiaCP before retrying. The existing account import workflow is available for accounts you intend to keep.
