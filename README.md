# CommitHub

CommitHub is a self-hosted dashboard that groups your Git commits by project. It reads local repositories, including commits you haven't pushed, and can also import activity from GitHub and GitLab. Filter by date or project and copy selected commit titles with one click.

## Quick start

You'll need a PHP-capable web server, PHP 8.2 or later with cURL, OpenSSL, and XMLWriter enabled, Git, and Composer.

1. Clone the repository and install the dependencies.

   ```text
   git clone https://github.com/CalvinChong123/CommitHub.git commithub
   cd commithub
   composer install
   ```

2. Serve the project with your preferred PHP web server. Set up a private data directory outside the web root and configure access rules as described in [Server setup](SETUP.md#server-setup).
3. Run `php manage.php setup-owner` from the project directory. Open the file path printed by the command, then visit your CommitHub URL and enter the code under **Set up first owner**.
4. Open **Security**, confirm your password, then scan the QR code with an authenticator app and enter its current code to enable two-factor authentication before setting up connections.

## Load your commits

- To use **Local Git**, sign in as the owner and open **Connections → Local Git**. Choose a repository or a folder containing repositories under the parent directory of your CommitHub installation. Enter the email addresses you commit with, or leave the field blank to use Git's global `user.email`.
- To use **GitHub or GitLab**, open **Connections** to link an account. Follow the [OAuth setup instructions](SETUP.md#connect-with-oauth) or use a [fine-grained GitHub token](SETUP.md#connect-github-with-a-fine-grained-token).

Return to **Commit activity**, choose a source if you have more than one, and set the date range. The sync status shows how many repositories have been checked.

## Copy commit titles

1. In **Commits by project**, expand a project and check individual commits. Use **Select all shown** to check all commits in the current project filter, including those in collapsed projects.
2. Click **Copy titles** to copy one title per line, with no commit hashes or dates. Selections are kept when you change the project filter.

See [SETUP.md](SETUP.md) for connection configuration, account recovery, and details on which commits are included.
