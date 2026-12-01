"use strict";

const dayMs = 86_400_000;
const shortDate = new Intl.DateTimeFormat("en-GB", { month: "short", day: "numeric", timeZone: "UTC" });
const longDate = new Intl.DateTimeFormat("en-GB", { dateStyle: "medium", timeZone: "UTC" });
const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
const projects = new Map();

const byId = (id) => document.getElementById(id);
const startInput = byId("start");
const endInput = byId("end");
const historySource = byId("history-source");
const rangeButtons = document.querySelectorAll("[data-range]");
const expandedProjects = new Set();
const selectedCommits = new Set();
const projectList = byId("project-list");
const selectShownCommits = byId("select-shown-commits");
const copyCommits = byId("copy-commits");
let selection;
let selectedProjects = [];
let connectionState = null;
let activeSync = null;
let attemptedSync = false;
let currentView = "activity";
let ownerMode = false;
const sessionChangeKey = "commithub-session-change";

function dateKey(timestamp) {
    return new Date(timestamp).toISOString().slice(0, 10);
}

function applyRange(start, end, preset, sync = true) {
    selection = { start, end };
    startInput.value = start;
    endInput.value = end;
    endInput.setCustomValidity("");
    for (const button of rangeButtons) {
        button.setAttribute("aria-pressed", String(button.dataset.range === preset));
    }
    if (sync && (historySource.value === "local" ? connectionState?.localGit : connectedCount())) void synchronize();
}

function selectPreset(preset, sync = true) {
    const now = new Date();
    const today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());
    applyRange(dateKey(today - (Number(preset) - 1) * dayMs), dateKey(today), preset, sync);
}

for (const button of rangeButtons) {
    button.addEventListener("click", () => {
        if (button.dataset.range === "custom") {
            startInput.focus();
            return;
        }
        selectPreset(button.dataset.range);
    });
}

function validateDates() {
    const tooEarly = startInput.value && endInput.value && endInput.valueAsNumber < startInput.valueAsNumber;
    endInput.setCustomValidity(tooEarly ? "Choose an end date on or after the start date." : "");
}

startInput.addEventListener("input", validateDates);
endInput.addEventListener("input", validateDates);
byId("date-form").addEventListener("submit", (event) => {
    event.preventDefault();
    validateDates();
    if (event.currentTarget.reportValidity()) {
        applyRange(startInput.value, endInput.value, "custom");
    }
});

function element(tag, className, content) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (content !== undefined) node.textContent = content;
    return node;
}

function renderActivity() {
    const first = Date.parse(selection.start);
    const last = Date.parse(selection.end);
    const numberOfDays = Math.round((last - first) / dayMs) + 1;
    selectedProjects = Array.from(projects.values(), (project) => ({
        ...project,
        commits: [...project.commits.values()].sort((a, b) => b.timestamp - a.timestamp || a.sha.localeCompare(b.sha)),
    })).sort((a, b) => b.commits.length - a.commits.length || a.namespace.localeCompare(b.namespace));

    const commits = selectedProjects.flatMap((project) => project.commits);
    const activeDays = new Set(commits.map((commit) => commit.date)).size;
    byId("commit-count").textContent = commits.length;
    byId("project-count").textContent = selectedProjects.length;
    byId("day-count").textContent = activeDays;
    byId("day-detail").textContent = "Of " + numberOfDays + (numberOfDays === 1 ? " day" : " days");
    renderChart(first, numberOfDays, commits);
    renderProjects();
}

function renderChart(first, numberOfDays, commits) {
    const chart = byId("chart");
    if (!commits.length) {
        byId("chart-description").textContent = "Commits in the selected period";
        chart.replaceChildren(element("p", "empty", activeSync ? "Waiting for the first matching commits…" : "No commits were loaded for this date range."));
        return;
    }

    const daysPerBar = Math.ceil(numberOfDays / 30);
    const buckets = Array(Math.ceil(numberOfDays / daysPerBar)).fill(0);
    for (const commit of commits) {
        const elapsed = (Date.parse(commit.date) - first) / dayMs;
        buckets[Math.floor(elapsed / daysPerBar)]++;
    }
    byId("chart-description").textContent = daysPerBar === 1 ? "Commits by day" : "Commits in " + daysPerBar + "-day intervals";
    const limit = Math.ceil(Math.max(...buckets) / 2) * 2;
    const grid = element("div", "chart-grid");
    const axisY = element("div", "axis-y");
    axisY.setAttribute("aria-hidden", "true");
    for (const value of [limit, limit / 2, 0]) axisY.append(element("span", "", value));
    const plot = element("div", "plot");
    plot.setAttribute("role", "group");
    plot.setAttribute("aria-label", "Commit counts over time");

    buckets.forEach((count, index) => {
        const from = first + index * daysPerBar * dayMs;
        const through = Math.min(from + (daysPerBar - 1) * dayMs, first + (numberOfDays - 1) * dayMs);
        const label = longDate.format(from) + (through !== from ? " – " + longDate.format(through) : "");
        const bar = element("div", "bar");
        bar.title = label + " · " + count + (count === 1 ? " commit" : " commits");
        bar.setAttribute("role", "img");
        bar.setAttribute("aria-label", bar.title);
        bar.style.setProperty("--height", count / limit * 100 + "%");
        bar.append(element("span"));
        plot.append(bar);
    });

    const axisX = element("div", "axis-x");
    axisX.setAttribute("aria-hidden", "true");
    const offsets = new Set([0, Math.floor((numberOfDays - 1) / 3), Math.floor((numberOfDays - 1) * 2 / 3), numberOfDays - 1]);
    for (const offset of offsets) axisX.append(element("span", "", shortDate.format(first + offset * dayMs)));
    const plotColumn = element("div");
    plotColumn.append(plot, axisX);
    grid.append(axisY, plotColumn);
    chart.replaceChildren(grid);
}

function projectKey(project) {
    return project.provider + "/" + project.id;
}

function commitKey(project, commit) {
    return projectKey(project) + "/" + commit.sha.toLowerCase();
}

function shownCommitCheckboxes() {
    return Array.from(projectList.querySelectorAll(".commit-checkbox"));
}

function updateCommitActions() {
    const shown = shownCommitCheckboxes();
    const checked = shown.filter((checkbox) => checkbox.checked).length;
    selectShownCommits.disabled = !shown.length;
    selectShownCommits.checked = shown.length > 0 && checked === shown.length;
    selectShownCommits.indeterminate = checked > 0 && checked < shown.length;
    const count = selectedCommits.size;
    copyCommits.disabled = count === 0;
    copyCommits.textContent = count ? "Copy titles (" + count + ")" : "Copy titles";
}

function setCommitSelection(checkbox) {
    if (checkbox.checked) selectedCommits.add(checkbox.value);
    else selectedCommits.delete(checkbox.value);
}

function clearCommitSelection() {
    selectedCommits.clear();
    notice("copy-status", "");
}

function renderProjects() {
    const query = byId("search").value.trim().toLowerCase();
    const provider = byId("provider").value;
    const shownProjects = selectedProjects.filter((project) => {
        const matchesProvider = provider === "all" || project.provider === provider;
        return matchesProvider && project.namespace.toLowerCase().includes(query);
    });
    byId("project-badge").textContent = shownProjects.length;
    if (!shownProjects.length) {
        const message = selectedProjects.length ? "No projects match these filters." : "No projects to display for this date range.";
        projectList.replaceChildren(element("p", "empty", message));
    } else {
        projectList.replaceChildren(...shownProjects.map(renderProject));
    }
    updateCommitActions();
}

function renderProject(project) {
    const gitlab = project.provider === "GitLab";
    const local = project.provider === "Local Git";
    const key = projectKey(project);
    const details = element("details", "repo");
    details.open = expandedProjects.has(key);
    details.addEventListener("toggle", () => {
        if (details.open) expandedProjects.add(key);
        else expandedProjects.delete(key);
    });
    const summary = element("summary");
    const chevron = element("span", "chevron", "›");
    chevron.setAttribute("aria-hidden", "true");
    const icon = element("span", gitlab ? "repo-icon gitlab" : "repo-icon", local ? "Git" : gitlab ? "GL" : "GH");
    icon.setAttribute("aria-hidden", "true");
    const title = element("span", "repo-title");
    title.append(element("strong", "", project.name), element("small", "", project.namespace));
    const provider = element("span", "provider-tag", project.provider);
    const count = project.commits.length + (project.commits.length === 1 ? " commit" : " commits");
    const activeDays = new Set(project.commits.map((commit) => commit.date)).size;
    const metrics = element("span", "repo-count", count);
    metrics.append(element("small", "", activeDays + (activeDays === 1 ? " active day" : " active days")));
    summary.append(chevron, icon, title, provider, metrics);

    const rows = element("ul", "commit-list");
    for (const commit of project.commits) {
        const row = element("li");
        const checkbox = element("input", "commit-checkbox");
        checkbox.type = "checkbox";
        checkbox.value = commitKey(project, commit);
        checkbox.checked = selectedCommits.has(checkbox.value);
        checkbox.setAttribute("aria-label", "Select " + commit.message);
        const time = element("time", "", shortDate.format(Date.parse(commit.date)));
        time.dateTime = commit.date;
        const message = element(commit.url ? "a" : "span", "commit-link", commit.message);
        if (commit.url) {
            message.href = commit.url;
            message.target = "_blank";
            message.rel = "noopener noreferrer";
        }
        const sha = element("code", "", commit.sha.slice(0, 7));
        sha.title = commit.sha;
        row.append(checkbox, message, sha, time);
        rows.append(row);
    }
    details.append(summary, rows);
    return details;
}

byId("search").addEventListener("input", renderProjects);
byId("provider").addEventListener("change", renderProjects);

projectList.addEventListener("change", (event) => {
    if (!event.target.matches(".commit-checkbox")) return;
    setCommitSelection(event.target);
    notice("copy-status", "");
    updateCommitActions();
});

selectShownCommits.addEventListener("change", () => {
    for (const checkbox of shownCommitCheckboxes()) {
        checkbox.checked = selectShownCommits.checked;
        setCommitSelection(checkbox);
    }
    notice("copy-status", "");
    updateCommitActions();
});

async function writeClipboard(text) {
    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);
            return;
        } catch {
            // Try the browser's copy command if clipboard access was denied.
        }
    }

    // Laragon's default .test URL uses HTTP, where the Clipboard API is unavailable.
    const field = element("textarea", "clipboard-buffer");
    field.value = text;
    field.readOnly = true;
    document.body.append(field);
    try {
        field.select();
        if (!document.execCommand("copy")) throw new Error("Copy command failed");
    } finally {
        const hadFocus = document.activeElement === field;
        field.remove();
        if (hadFocus) copyCommits.focus();
    }
}

copyCommits.addEventListener("click", async () => {
    const currentProjects = selectedProjects;
    const titles = currentProjects.flatMap((project) => project.commits
        .filter((commit) => selectedCommits.has(commitKey(project, commit)))
        .map((commit) => commit.message));
    if (!titles.length) return;

    notice("copy-status", "");
    try {
        await writeClipboard(titles.join("\n"));
        if (selectedProjects !== currentProjects) return;
        notice("copy-status", titles.length === 1 ? "Copied 1 commit title." : "Copied " + titles.length + " commit titles.");
    } catch {
        if (selectedProjects === currentProjects) {
            notice("copy-status", "Could not copy commit titles. Check your browser’s clipboard permissions and try again.", true);
        }
    }
});

function connectedCount() {
    return Object.values(connectionState?.providers ?? {}).filter((provider) => provider.login).length;
}

async function request(action, data, signal) {
    const options = { signal, cache: "no-store" };
    if (data !== undefined) {
        options.method = "POST";
        options.headers = { "Content-Type": "application/json", "X-CSRF-Token": connectionState.csrf };
        options.body = JSON.stringify(data);
    }
    const response = await fetch("api.php?action=" + action, options);
    const payload = await response.json().catch(() => null);
    if (!response.ok || !payload) {
        const error = new Error(payload?.error ?? "Could not reach the CommitHub service. Check that Laragon is running.");
        error.status = response.status;
        if ((connectionState?.user && response.status === 401) || (response.status === 403 && payload?.sessionChanged)) {
            void loadState();
        }
        throw error;
    }
    return payload;
}

function notice(id, message, error = false) {
    const node = byId(id);
    node.textContent = message;
    node.hidden = !message;
    node.classList.toggle("warning", error);
}

function receiveState(state) {
    const previousIdentity = connectionState?.user?.username;
    const wasLocal = Boolean(connectionState?.localGit);
    connectionState = state;
    byId("session-status").hidden = true;
    const signedIn = Boolean(state.user);
    if (previousIdentity !== state.user?.username || !signedIn) resetWorkspace();
    byId("shell").classList.toggle("signed-in", signedIn);
    byId("navigation").hidden = !signedIn;
    byId("menu").hidden = !signedIn;
    byId("sign-out").hidden = !signedIn;
    byId("signed-in-user").hidden = !signedIn;
    byId("signed-in-user").textContent = state.user?.username ?? "";
    for (const crumb of document.querySelectorAll(".workspace-crumb")) crumb.hidden = !signedIn;
    byId("auth-submit").disabled = false;
    byId("auth-switch").disabled = false;
    byId("auth-switch").hidden = state.ownerReady;
    byId("team-nav").hidden = !isAdmin();
    if (!signedIn) {
        byId("connection-count").textContent = "";
        if (state.ownerReady && ownerMode) showAuthMode(false);
        showView();
        return;
    }
    renderSecurity();
    renderLocalGit();
    renderConnections();
    if (state.notice) notice("connection-status", state.notice.message, state.notice.error);
    const count = connectedCount();
    const available = !!state.localGit || count > 0;
    const accountLabel = count ? count + (count === 1 ? " account connected" : " accounts connected") : "";
    byId("connection-count").textContent = [state.localGit ? "Local Git" : "", accountLabel].filter(Boolean).join(" · ") || "No sources connected";
    byId("connection-link").hidden = !available;
    byId("connect-first").hidden = available;
    byId("activity-data").hidden = !available;
    byId("refresh").hidden = !available;
    historySource.hidden = !state.localGit;
    historySource.options[0].disabled = !state.localGit;
    historySource.options[1].disabled = count === 0;
    if (!state.localGit) historySource.value = "remote";
    else if (!wasLocal || previousIdentity !== state.user.username || !count) historySource.value = "local";
    const selectedProvider = byId("provider").value;
    for (const option of byId("provider").options) {
        option.disabled = option.value !== "all" && !state.providers[option.value.toLowerCase()]?.login;
    }
    byId("provider").value = state.providers[selectedProvider.toLowerCase()]?.login ? selectedProvider : "all";
    updateActivitySource();
    showView();
}

function updateActivitySource() {
    const local = historySource.value === "local";
    byId("provider").hidden = local;
    if (local) byId("provider").value = "all";
    const scope = byId("github-scope");
    scope.hidden = local || connectionState.providers.github.method !== "public";
    scope.textContent = "Your existing public GitHub connection covers indexed default branches. Continue with GitHub to include authorized repositories and more branches.";
}

function resetWorkspace() {
    stopSync();
    attemptedSync = false;
    projects.clear();
    clearCommitSelection();
    expandedProjects.clear();
    byId("providers").replaceChildren();
    byId("local-git-card").hidden = true;
    byId("local-git-form").reset();
    byId("local-git-status").textContent = "";
    byId("local-git-directory-help").textContent = "";
    byId("search").value = "";
    byId("provider").value = "all";
    selectPreset("14", false);
    renderActivity();
    notice("activity-status", "");
    notice("connection-status", "");
    renderWarnings([]);
    clearPairing();
    byId("member-form").reset();
    byId("challenge-form").reset();
    notice("challenge-status", "");
    notice("team-status", "");
    notice("security-status", "");
}

async function loadState() {
    try {
        receiveState(await request("status"));
    } catch (error) {
        let status = "session-status";
        if (connectionState?.user) status = "activity-status";
        else if (connectionState?.challenge) status = "challenge-status";
        else if (connectionState) status = "auth-status";
        notice(status, error.message, true);
    }
}

function announceSessionChange() {
    try {
        localStorage.setItem(sessionChangeKey, String(Date.now()) + ":" + Math.random());
    } catch {
        // Authentication still works when browser storage is unavailable.
    }
}

const authForm = byId("auth-form");
function showAuthMode(setup) {
    ownerMode = setup;
    byId("auth-heading").textContent = setup ? "Set up the first owner" : "Sign in to CommitHub";
    byId("auth-description").textContent = setup
        ? "Use the local setup code to create the owner, or enter the credentials of your existing CommitHub account."
        : "Sign in to view the commit activity for your connected accounts.";
    byId("auth-submit").textContent = setup ? "Set up owner" : "Sign in";
    byId("auth-switch").textContent = setup ? (connectionState?.user ? "Back to Security" : "Back to sign in") : "Set up first owner";
    byId("owner-code").hidden = !setup;
    authForm.elements.setupCode.required = setup;
    authForm.elements.username.readOnly = setup && Boolean(connectionState?.user);
    if (authForm.elements.username.readOnly) authForm.elements.username.value = connectionState.user.username;
    authForm.elements.password.value = "";
    authForm.elements.setupCode.value = "";
    notice("auth-status", "");
}

byId("auth-switch").addEventListener("click", () => {
    if (ownerMode && connectionState?.user) {
        location.hash = "security";
        return;
    }
    showAuthMode(!ownerMode);
    authForm.elements.username.focus();
});
authForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    const submit = byId("auth-submit");
    const switchMode = byId("auth-switch");
    submit.disabled = true;
    switchMode.disabled = true;
    notice("auth-status", "");
    const settingUpOwner = ownerMode;
    const data = { username: authForm.elements.username.value, password: authForm.elements.password.value };
    if (settingUpOwner) data.setupCode = authForm.elements.setupCode.value;
    try {
        const state = await request(settingUpOwner ? "bootstrap-owner" : "login", data);
        authForm.reset();
        showAuthMode(false);
        if (settingUpOwner) location.hash = "security";
        receiveState(state);
        announceSessionChange();
        if (state.challenge) byId("challenge-form").elements.code.focus();
        else byId("main").focus();
    } catch (error) {
        authForm.elements.password.value = "";
        notice("auth-status", error.message, true);
    } finally {
        submit.disabled = false;
        switchMode.disabled = false;
    }
});
async function signOut(event) {
    const button = event.currentTarget;
    button.disabled = true;
    stopSync();
    try {
        receiveState(await request("logout", {}));
        announceSessionChange();
        showAuthMode(false);
        authForm.elements.username.focus();
    } catch (error) {
        const status = currentView === "connections" ? "connection-status" : currentView + "-status";
        notice(connectionState.challenge ? "challenge-status" : status, error.message, true);
    } finally {
        button.disabled = false;
    }
}
byId("sign-out").addEventListener("click", signOut);
byId("challenge-cancel").addEventListener("click", signOut);
byId("challenge-form").addEventListener("submit", async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = event.submitter;
    button.disabled = true;
    try {
        receiveState(await request("mfa-verify", { code: form.elements.code.value }));
        form.reset();
        announceSessionChange();
        byId("main").focus();
    } catch (error) {
        form.reset();
        notice("challenge-status", error.message, true);
    } finally {
        button.disabled = false;
    }
});
window.addEventListener("storage", (event) => {
    if (event.key === sessionChangeKey) void loadState();
});

function isAdmin() {
    return ["owner", "admin"].includes(connectionState?.user?.role);
}

function clearPairing() {
    byId("mfa-pairing").hidden = true;
    byId("mfa-qr").removeAttribute("src");
    byId("mfa-secret").textContent = "";
    byId("mfa-start").reset();
    byId("mfa-confirm").reset();
}

function renderSecurity() {
    const verified = connectionState.user.mfa;
    byId("mfa-description").textContent = verified
        ? "Two-factor authentication is enabled. New logins require an authenticator code."
        : "Set up an authenticator before changing connections or managing users.";
    byId("mfa-start").hidden = verified;
    if (verified) clearPairing();
    byId("owner-invite").hidden = connectionState.ownerReady;
    byId("member-form").hidden = !verified || !isAdmin();
    byId("team-mfa").hidden = verified || !isAdmin();
}

function showMfaRequirement() {
    location.hash = "security";
    notice("security-status", "Set up two-factor authentication before changing connections.", true);
}

byId("mfa-start").addEventListener("submit", async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = event.submitter;
    button.disabled = true;
    notice("security-status", "");
    try {
        const pairing = await request("mfa-start", { password: form.elements.password.value });
        byId("mfa-qr").src = pairing.qr;
        byId("mfa-secret").textContent = pairing.secret;
        byId("mfa-pairing").hidden = false;
        form.hidden = true;
        byId("mfa-confirm").elements.code.focus();
    } catch (error) {
        notice("security-status", error.message, true);
    } finally {
        form.reset();
        button.disabled = false;
    }
});
byId("mfa-confirm").addEventListener("submit", async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = event.submitter;
    button.disabled = true;
    try {
        receiveState(await request("mfa-confirm", { code: form.elements.code.value }));
        notice("security-status", "Two-factor authentication enabled.");
        announceSessionChange();
    } catch (error) {
        notice("security-status", error.message, true);
    } finally {
        form.reset();
        button.disabled = false;
    }
});
byId("member-form").addEventListener("submit", async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = event.submitter;
    const values = Object.fromEntries(new FormData(form));
    button.disabled = true;
    try {
        await request("create-member", values);
        form.reset();
        notice("team-status", "Account created for " + values.username + ".");
    } catch (error) {
        notice("team-status", error.message, true);
    } finally {
        form.elements.password.value = "";
        button.disabled = false;
    }
});

async function changeConnection(action, data, button, message) {
    if (!connectionState.user.mfa) {
        showMfaRequirement();
        return;
    }
    const identity = connectionState.user.username;
    button.disabled = true;
    notice("connection-status", action === "github-token-connect" ? "Verifying the GitHub token…" : "");
    try {
        const result = await request(action, data);
        if (connectionState.user?.username !== identity) return;
        if (action === "oauth-start") {
            window.location.assign(result.url);
            return;
        }
        stopSync();
        attemptedSync = false;
        projects.clear();
        clearCommitSelection();
        renderActivity();
        notice("activity-status", "");
        renderWarnings([]);
        receiveState(result);
        notice("connection-status", message);
    } catch (error) {
        notice("connection-status", error.message, true);
    } finally {
        button.disabled = false;
    }
}

function renderConnections() {
    const nodes = [];
    for (const [id, provider] of Object.entries(connectionState.providers)) {
        const gitlab = id === "gitlab";
        const publicMode = provider.method === "public";
        const card = byId("provider-template").content.firstElementChild.cloneNode(true);
        const icon = card.querySelector(".repo-icon");
        icon.textContent = gitlab ? "GL" : "GH";
        icon.classList.toggle("gitlab", gitlab);
        card.querySelector("h3").textContent = provider.name;
        card.querySelector(".provider-account").textContent = provider.login
            ? "@" + provider.login + " · " + (publicMode ? "Public commits" : provider.method === "oauth" ? "OAuth" : "Access token")
            : "Not connected";

        const oauth = card.querySelector(".oauth");
        oauth.hidden = false;
        oauth.textContent = "Continue with " + provider.name;
        oauth.classList.add("primary");
        const setup = card.querySelector(".oauth-setup");
        const canConfigure = isAdmin() && connectionState.user.mfa;
        setup.hidden = provider.oauth && !canConfigure;
        setup.querySelector("summary").textContent = provider.oauth ? "OAuth settings" : "Set up OAuth";
        setup.querySelector(".callback-url").textContent = provider.callback;
        const registration = setup.querySelector(".oauth-registration");
        registration.href = gitlab
            ? "https://gitlab.com/-/user_settings/applications"
            : "https://github.com/settings/applications/new";
        registration.textContent = "Register an OAuth app on " + provider.name + " ↗";
        registration.hidden = !canConfigure;
        const setupHelp = setup.querySelector(".oauth-help");
        setupHelp.textContent = canConfigure
            ? (gitlab
                ? "Register an application with the callback URL below. Select Confidential and read_api, then enter its Application ID and Secret here."
                : "Register a GitHub OAuth App with the callback URL below. Copy its Client ID, choose Generate a new client secret, and enter both here.")
            : isAdmin()
                ? "Enable two-factor authentication in Security before saving OAuth settings."
                : "Ask a CommitHub administrator to set up this provider.";
        const oauthConfig = setup.querySelector(".oauth-config");
        oauthConfig.hidden = !canConfigure;
        oauthConfig.addEventListener("submit", async (event) => {
            event.preventDefault();
            const button = event.submitter;
            const values = Object.fromEntries(new FormData(oauthConfig));
            button.disabled = true;
            try {
                receiveState(await request("save-oauth", { provider: id, ...values }));
                notice("connection-status", provider.name + " OAuth settings saved. Choose Continue with " + provider.name + " to authorize.");
            } catch (error) {
                notice("connection-status", error.message, true);
            } finally {
                oauthConfig.elements.clientSecret.value = "";
                button.disabled = false;
            }
        });
        oauth.addEventListener("click", () => {
            if (provider.oauth) {
                void changeConnection("oauth-start", { provider: id }, oauth);
            } else {
                setup.open = true;
                setup.querySelector("summary").focus();
                notice("connection-status", provider.name + " sign-in needs a one-time application setup. Use the callback URL below.");
            }
        });

        const disconnect = card.querySelector(".disconnect");
        disconnect.hidden = !provider.login;
        disconnect.setAttribute("aria-label", "Disconnect " + provider.name);
        disconnect.addEventListener("click", () => void changeConnection("disconnect", { provider: id }, disconnect, provider.name + " disconnected."));

        const githubToken = card.querySelector(".github-token");
        if (gitlab) {
            githubToken.remove();
        } else {
            setup.name = "github-connection-method";
            githubToken.name = setup.name;
            githubToken.hidden = false;
            githubToken.open = !provider.oauth && !provider.login;
            const tokenForm = githubToken.querySelector("form");
            tokenForm.hidden = !connectionState.user.mfa;
            githubToken.querySelector(".github-token-mfa").hidden = connectionState.user.mfa;
            tokenForm.addEventListener("submit", (event) => {
                event.preventDefault();
                const token = tokenForm.elements.token.value.trim();
                tokenForm.reset();
                void changeConnection("github-token-connect", { token }, event.submitter, "GitHub account connected.");
            });
        }

        const aliasDetails = card.querySelector(".alias-details");
        aliasDetails.hidden = !gitlab || !provider.login;
        const aliasForm = card.querySelector(".alias-form");
        aliasForm.elements.aliases.value = provider.aliases.join(", ");
        aliasForm.addEventListener("submit", (event) => {
            event.preventDefault();
            void changeConnection("save-aliases", { aliases: aliasForm.elements.aliases.value }, event.submitter, "Commit email addresses saved.");
        });
        nodes.push(card);
    }
    byId("providers").replaceChildren(...nodes);
}

function renderLocalGit() {
    const { user, localGit, localGitRoot } = connectionState;
    byId("local-git-card").hidden = user.role !== "owner";
    if (user.role !== "owner") return;
    const form = byId("local-git-form");
    form.hidden = !user.mfa;
    byId("local-git-mfa").hidden = user.mfa;
    byId("local-git-status").textContent = localGit?.directory ?? "Not connected";
    byId("local-git-disconnect").hidden = !localGit;
    form.elements.directory.value = localGit?.directory ?? localGitRoot ?? "";
    form.elements.emails.value = localGit?.emails.join(", ") ?? "";
    byId("local-git-directory-help").textContent = localGitRoot ? "Choose a repository or a folder containing repositories under " + localGitRoot + "." : "";
    byId("local-git-save").textContent = localGit ? "Save Local Git settings" : "Enable Local Git";
}

byId("local-git-form").addEventListener("submit", (event) => {
    event.preventDefault();
    void changeConnection("save-local-git", Object.fromEntries(new FormData(event.currentTarget)), event.submitter, "Local Git is ready to sync.");
});
byId("local-git-disconnect").addEventListener("click", (event) => {
    void changeConnection("disconnect-local-git", {}, event.currentTarget, "Local Git disconnected.");
});

function stopSync() {
    activeSync?.abort();
    activeSync = null;
    byId("activity-status").classList.remove("is-syncing");
    byId("refresh").disabled = false;
}

function renderWarnings(messages) {
    const warnings = byId("sync-warnings");
    warnings.hidden = !messages.length;
    const entries = messages.slice(0, 10);
    if (messages.length > entries.length) {
        entries.push("And " + (messages.length - entries.length) + " more access warnings.");
    }
    const details = element("ul");
    details.append(...entries.map((message) => element("li", "", message)));
    warnings.replaceChildren(element("strong", "", "Some commit history is missing"), details);
}

function storeChunks(chunks) {
    for (const { project, commits } of chunks) {
        const key = projectKey(project);
        if (!projects.has(key)) projects.set(key, { ...project, commits: new Map() });
        const saved = projects.get(key).commits;
        for (const commit of commits) saved.set(commit.sha.toLowerCase(), commit);
    }
}

async function syncStep(id, sequence, signal) {
    try {
        return await request("sync-step", { id, sequence }, signal);
    } catch (error) {
        if (signal.aborted || (error.status < 500 && error.status !== undefined)) throw error;
        await new Promise((resolve) => setTimeout(resolve, 500));
        return request("sync-step", { id, sequence }, signal);
    }
}

async function synchronize() {
    stopSync();
    attemptedSync = true;
    const controller = new AbortController();
    activeSync = controller;
    const { signal } = controller;
    const warnings = [];
    const source = historySource.value;
    const local = source === "local";
    const github = connectionState.providers.github;
    projects.clear();
    clearCommitSelection();
    byId("refresh").disabled = true;
    byId("activity-status").classList.add("is-syncing");
    notice("activity-status", local ? "Reading local Git repositories…" : github.login ? "Looking up GitHub account commits…" : "Connecting to GitLab…");
    renderWarnings([]);
    renderActivity();
    try {
        const { id } = await request("start-sync", { ...selection, timezone, source }, signal);
        let sequence = 0;
        while (!signal.aborted) {
            const result = await syncStep(id, sequence, signal);
            if (signal.aborted) return;
            sequence = result.sequence;
            storeChunks(result.chunks);
            warnings.push(...result.warnings);
            const repositories = result.scanned + (result.scanned === 1 ? " repository" : " repositories");
            if (result.done) {
                const publicOnly = !local && connectedCount() === 1 && github.method === "public";
                const scanned = result.skipped ? repositories + " checked · " + result.skipped + " skipped." : repositories + " checked.";
                const completion = publicOnly ? "Public GitHub search complete." : "Sync complete. " + scanned;
                notice("activity-status", warnings.length ? "Sync finished with gaps." + (publicOnly ? "" : " " + scanned) : completion, warnings.length > 0);
                break;
            }
            notice("activity-status", result.searching ? "Looking up GitHub account commits…" : "Syncing " + result.provider + " · " + repositories + " checked");
        }
    } catch (error) {
        if (signal.aborted) return;
        warnings.push(error.message);
        notice("activity-status", "Sync stopped. Showing any commits received so far.", true);
    } finally {
        if (activeSync === controller) {
            stopSync();
            renderActivity();
            renderWarnings(warnings);
        }
    }
}

byId("refresh").addEventListener("click", () => void synchronize());
historySource.addEventListener("change", () => {
    updateActivitySource();
    void synchronize();
});

const themeButton = byId("theme");
function setTheme(theme) {
    document.documentElement.dataset.theme = theme;
    themeButton.textContent = theme === "dark" ? "☀" : "☾";
    themeButton.setAttribute("aria-label", theme === "dark" ? "Use light theme" : "Use dark theme");
}
try {
    setTheme(localStorage.getItem("commithub-theme") === "light" ? "light" : "dark");
} catch {
    setTheme("dark");
}
themeButton.addEventListener("click", () => {
    const theme = document.documentElement.dataset.theme === "dark" ? "light" : "dark";
    setTheme(theme);
    try {
        localStorage.setItem("commithub-theme", theme);
    } catch {
        // The theme remains usable when browser storage is disabled.
    }
});

function setMenu(open) {
    byId("navigation").classList.toggle("open", open);
    byId("menu").setAttribute("aria-expanded", String(open));
}
byId("menu").addEventListener("click", () => {
    setMenu(byId("menu").getAttribute("aria-expanded") === "false");
});
document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && byId("menu").getAttribute("aria-expanded") === "true") {
        setMenu(false);
        byId("menu").focus();
    }
});

function showView() {
    const route = location.hash.slice(1);
    const view = ["connections", "security"].includes(route) || (route === "team" && isAdmin()) ? route : "activity";
    currentView = view;
    const signedIn = Boolean(connectionState?.user);
    const ownerSetup = signedIn && route === "owner-setup" && !connectionState.ownerReady;
    const challenge = Boolean(connectionState?.challenge);
    byId("auth-view").hidden = !connectionState || challenge || (signedIn && !ownerSetup);
    byId("challenge-view").hidden = !challenge;
    for (const section of ["activity", "connections", "security", "team"]) {
        byId(section + "-view").hidden = !signedIn || ownerSetup || view !== section;
    }
    if (ownerSetup && !ownerMode) showAuthMode(true);
    if (signedIn && !ownerSetup && ownerMode) showAuthMode(false);
    const titles = { activity: "Commit activity", connections: "Connections", security: "Security", team: "Team & access" };
    byId("breadcrumb").textContent = signedIn && !ownerSetup ? titles[view] : "CommitHub";
    for (const link of document.querySelectorAll("nav [data-view]")) {
        if (link.dataset.view === view) link.setAttribute("aria-current", "page");
        else link.removeAttribute("aria-current");
    }
    setMenu(false);
    if (signedIn && !ownerSetup && view === "activity" && (connectionState.localGit || connectedCount()) && !attemptedSync) void synchronize();
}

window.addEventListener("hashchange", () => {
    if (location.hash === "#main") return;
    showView();
    byId("main").focus({ preventScroll: true });
    window.scrollTo(0, 0);
});
selectPreset("14", false);
showView();
byId("range-note").textContent = "Dates use the commit timestamp in " + timezone + ".";
void loadState();
