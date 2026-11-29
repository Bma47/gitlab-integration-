# GitLab Automation Integration

A PHP webhook integration that connects GitLab project activity with Monday.com, BookStack, and Slack to support development workflow automation.

## What it does

- Processes GitLab push and pipeline webhook events.
- Maps GitLab projects to Monday.com boards.
- Extracts task or ticket references from commit messages and branch names.
- Updates Monday.com item statuses based on deployment branches and pipeline results.
- Creates BookStack changelog entries for push, pipeline, and comment events.
- Sends Slack notifications when release or pipeline statuses change.

## Workflow

```text
GitLab push / pipeline / comment
              |
              v
       Webhook handler
              |
      +-------+--------+
      |       |        |
      v       v        v
   Monday   BookStack  Slack
   status   changelog  alerts
   updates  pages
```

## Technologies

- PHP
- GitLab Webhooks and REST API
- Monday.com GraphQL API
- BookStack API
- Slack Incoming Webhooks
- cURL and JSON

## Configuration

Configure API credentials, project-to-board mappings, and Monday.com column IDs in the deployment configuration. Keep all tokens and webhook URLs outside the repository.

**Security note:** Never commit GitLab access tokens, Monday.com API keys, or Slack webhook URLs. If a credential was ever committed, revoke and rotate it; deleting it from the latest source does not remove it from Git history.

## Architecture note

This repository contains a module intended to run within a shared PHP integration application. It references shared classes and configuration that are not included in this repository, so it is not a standalone installation package.

## Author

**Bashir Malla Ali** · [GitHub](https://github.com/Bma47) · [Portfolio](https://bashirmallaali.com)
