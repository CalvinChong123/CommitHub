# CommitHub setup

## Server setup

1. Run `composer install` from the CommitHub folder. CommitHub uses PHP 8.2 or later with cURL, OpenSSL, and XMLWriter.
2. Create a private directory outside the web root for CommitHub data. Set `COMMIT_HUB_DATA_DIR` to its absolute path in both the web server's PHP environment and your terminal. The PHP process and the account running setup commands need read and write access to that directory.
3. Configure your web server to serve the CommitHub directory with `index.html` as the default document and to execute PHP files. Deny HTTP access to Git metadata, `vendor/`, `composer.json`, `composer.lock`, and the internal PHP files `accounts.php`, `providers.php`, `security.php`, `sync.php`, `local-git.php`, and `manage.php`. On Apache, the included `.htaccess` covers the dependency files and internal scripts when overrides are enabled. Configure Git metadata protection in the server as well.

## Sign in to CommitHub

1. For the first owner, run `php manage.php setup-owner` in the CommitHub folder with `COMMIT_HUB_DATA_DIR` set. Open the `owner-setup.txt` file at the path printed by the command and enter the code under **Set up first owner**. Use your existing CommitHub username and password to keep its connections, or choose a new username and password.
2. In **Security**, confirm your password, scan the authenticator QR code or enter its setup key, and submit a current code to enable 2FA. Your first password-only login can open the dashboard. Changes to provider connections and account management require 2FA. Once enabled, each new login requires a six-digit code.
3. Owners and admins create user accounts under **Team & access** after verifying 2FA. Each linked GitHub or GitLab account is stored under the CommitHub user who linked it. Signing in from another browser restores that user's connections.

If an authenticator is lost, use `php manage.php reset-mfa <username>` locally. This resets the authenticator and revokes existing login sessions for that account.

## Read commits from Local Git

As the CommitHub owner, verify your authenticator and enable **Local Git** in **Connections**. Choose a repository or a folder with Git repositories directly inside it. The allowed root is the parent directory of the CommitHub installation. The PHP process needs access to Git and to the repositories. Leave the author email field blank to use Git’s global `user.email` for the account running PHP, or enter the addresses you use for commits.

**Activity** opens with Local Git selected once it is enabled. It reads local branches, remote-tracking branches, and tags, including unpublished commits. CommitHub reads the repositories as they are on disk. Fetch or pull in your usual Git client to update the local history. Use the history source selector to view your connected GitHub and GitLab accounts separately.

## Connect with OAuth

1. Sign in as the CommitHub owner or an admin with a verified authenticator. Open **Connections**, choose **Continue with GitHub** or **Continue with GitLab**, and copy the provider's callback URL. Use the same CommitHub origin for setup and sign-in.
2. Register a [GitHub OAuth App](https://github.com/settings/applications/new) or a [GitLab.com OAuth application](https://gitlab.com/-/user_settings/applications) named **CommitHub**. Use the callback displayed in CommitHub.
   - For GitHub, use your CommitHub URL as the **Homepage URL**. After registering, copy **Client ID** and select **Generate a new client secret**. GitHub's `repo` scope grants read and write access to private repositories. CommitHub only calls read APIs.
   - For GitLab, select **Confidential** and **read_api**. Copy **Application ID** and **Secret** after saving the application.
3. Copy the provider's Client ID and Client Secret into **Set up OAuth** on the Connections page and choose **Save OAuth configuration**. For file-based configuration, set `COMMIT_HUB_CONFIG` to the absolute path of a private PHP configuration file outside the web root. A provider configured in the UI takes precedence over that file.
4. Choose **Continue with GitHub** or **Continue with GitLab**. The browser opens the provider's authorization page and returns to CommitHub after you approve it. Disconnecting removes the connection from the signed-in CommitHub account. You can revoke the grant or token on the provider.

## Connect GitHub with a fine-grained token

1. [Generate a fine-grained token](https://github.com/settings/personal-access-tokens/new). Choose your personal account or an organization as the **Resource owner**, select the repositories you want, then grant **Contents → Read-only**.
2. Sign in to CommitHub with verified 2FA. Open **Connections → GitHub → Use a GitHub access token** and paste the token into the local page. CommitHub verifies the GitHub identity and saves the connection to your CommitHub account. This method works without an OAuth app.
3. Return to **Commit activity** to sync. The token covers the permitted repositories of one resource owner. GitHub account search can also find indexed public commits in other repositories. When a token expires, use the same form to replace it.

## What activity includes

- GitHub searches indexed commits by account username across repositories. An authorized connection also scans repositories available through ownership, collaboration or organization membership, across visible branches and tags.
- GitLab.com scans projects the authenticated account is a member of and their repository history, matching commit author emails against account and additional addresses.
- Date ranges include both endpoints and use the browser time zone. The date is based on the Git commit's committer timestamp. A commit reachable through several branches counts once per repository. The same SHA in distinct repositories is counted in each.
- Remote coverage depends on each provider's search index and repository access. Local Git covers commits reachable from the refs on disk. Check the sync status and any access warnings after an import.
- Account records and provider credentials are stored encrypted in the `accounts/` subdirectory of the private data directory. Browser login sessions expire 24 hours after sign-in, including authenticator verification when enabled. The activity view fetches the selected range again when opened in a new page session.
