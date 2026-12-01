# CommitHub

CommitHub is a self-hosted dashboard that groups your Git commits by project. It reads local repositories, including commits you haven't pushed, and can also import activity from GitHub and GitLab. Select a date range and copy the commit titles you need for a timesheet.

## Quick start on Windows

You'll need Laragon with Apache, Git, Composer, and PHP 8.2 or later with cURL, OpenSSL, and XMLWriter enabled. Use the Laragon terminal so the commands use the PHP version selected in Laragon.

1. Clone the repository into Laragon's web root, install the dependencies, and generate the first-owner setup code.

   ```powershell
   Set-Location C:\laragon\www
   git clone https://github.com/CalvinChong123/CommitHub.git commithub
   Set-Location commithub
   composer install
   php manage.php setup-owner
   ```

2. Start Apache in Laragon and open [http://commithub.test/](http://commithub.test/). If the hostname hasn't been generated, click **Reload** in Laragon.
3. Open `C:\laragon\usr\commithub\owner-setup.txt` and enter its code under **Set up first owner** to create your account.
4. Open **Security**, confirm your password, then scan the QR code with an authenticator app and enter its current code to enable two-factor authentication.

## Load your commits

- To use **Local Git**, sign in as the owner and open **Connections → Local Git**. Enter the path to a repository or a folder with repositories directly inside it. The default allowed folder is `C:\laragon\www`. Enter the email addresses you commit with, or leave the field blank to use Git's global `user.email`.
- To use **GitHub or GitLab**, open **Connections** to link an account. Follow the [OAuth setup instructions](SETUP.md#connect-with-oauth) or use a [fine-grained GitHub token](SETUP.md#connect-github-with-a-fine-grained-token).

Return to **Commit activity**, choose a source if you have more than one, and set the date range. The sync status shows how many repositories have been checked.

## Copy titles for a timesheet

1. In **Commits by project**, expand a project and check individual commits. Use **Select all shown** to check all commits in the current project filter, including those in collapsed projects.
2. Click **Copy titles** and paste into your timesheet. The copied text contains one title per line, with no commit hashes or dates. Selections are kept when you change the project filter.

See [SETUP.md](SETUP.md) for connection configuration, account recovery, and details on which commits are included.
