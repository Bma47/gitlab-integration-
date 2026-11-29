<?php

namespace Monday\Core\Modules\Gitlab;

use JetBrains\PhpStorm\NoReturn;
use Monday\Core\API;
use Monday\Core\Http;
use Monday\Core\MondayHelper;
use Monday\Core\Config;
use Monday\Core\Modules\Bookstack\Model as BookstackModel;

class Model
{
    private static array $project_name_to_board = [
        'Bodystore' => 1467780313,
    ];

    private static string $gitlab_api_url = 'https://gitlab.com/api/v4';
    private static string $url = "https://api.monday.com/v2";
    private static string $api_key = '';
    public static string $gitlab_private_token = ''; // Configure via environment or secret manager.

    public static function handleEvent(): void
    {
        date_default_timezone_set('Europe/Amsterdam');
        self::$api_key = config['monday_api_key_aaron'];

        // Initialize BookStack shelf
        BookstackModel::initializeShelf();

        if (empty(self::$api_key)) {
            logError('Monday.com API key not configured');
            API::setResult(false, "Monday.com API key missing");
            return;
        }

        // Log received data for debugging
        $data = file_get_contents('php://input');
        if ($data) {
            file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/data_received.json', $data);
            $_POST = json_decode($data, true) ?? $_POST;
        }

        $projectId = $_POST['project']['id'] ?? null;
        $projectName = $_POST['project']['name'] ?? null;
        $boardId = self::getBoardId($projectId, $projectName);

        if (!$boardId) {
            logError("No board ID found for project: $projectName (ID: $projectId)");
            // Still create BookStack entries for unknown projects
            if (isset($_POST['commits'])) {
                BookstackModel::createPushEntry($_POST, 0);
            }
            if (isset($_POST['builds']) || (isset($_POST['object_attributes']) && $_POST['object_kind'] === 'pipeline')) {
                BookstackModel::createPipelineEntry($_POST, 0);
            }
            if (isset($_POST['object_kind']) && $_POST['object_kind'] === 'note') {
                BookstackModel::createCommentEntry($_POST, 0);
            }
            logError('Created Bookstack entries for unknown board');
            return;
        }

        // Handle different event types
        if (isset($_POST['commits'])) {
            self::handleCommitEvent($_POST, $boardId, $projectId);
        }

        if (isset($_POST['builds']) || (isset($_POST['object_attributes']) && $_POST['object_kind'] === 'pipeline')) {
            self::handlePipelineEvent($_POST, $boardId, $projectId);
        }

        if (isset($_POST['object_kind']) && $_POST['object_kind'] === 'note') {
            BookstackModel::createCommentEntry($_POST, $boardId);
        }
    }

    private static function getBoardId($projectId, $projectName): ?int
    {
        if ($projectId && isset(config['project_repository_details'][$projectId]['board_id'])) {
            $boardId = config['project_repository_details'][$projectId]['board_id'];
            logError("Found board ID from config: $boardId for project ID: $projectId");
            return $boardId;
        }

        if ($projectName && isset(self::$project_name_to_board[$projectName])) {
            $boardId = self::$project_name_to_board[$projectName];
            logError("Found board ID from project name mapping: $boardId for project name: $projectName");
            return $boardId;
        }

        logError("No board ID found for project: $projectName (ID: $projectId)");
        return null;
    }

    private static function handleCommitEvent(array $data, int $boardId, int $projectId): void
    {
        // Always create Bookstack entry
        if (!empty($data['commits'])) {
            BookstackModel::createPushEntry($data, $boardId);
            logError('Created Bookstack push entry for project ' . $projectId);
        }

        $pulseIds = [];
        foreach ($data['commits'] as $currentCommit) {
            $commit_title = $currentCommit['message'] ?? $currentCommit['title'] ?? '';
            if (preg_match('/\[#(\d+)\]/', $commit_title, $matches)) {
                $pulseIds[] = $matches[1];
                logError('Found pulse ID: ' . $matches[1] . ' in commit: ' . $commit_title);
                break;
            }
        }

        if (empty($pulseIds)) {
            logError('No pulse IDs found in commit messages');
            return;
        }

        foreach ($pulseIds as $pulseId) {
            self::handlePushCase($data, $boardId, $pulseId, $projectId);
        }

        logError('Updated tickets properly...');
    }

    private static function handlePipelineEvent(array $data, int $boardId, int $projectId): void
    {
        // Always create Bookstack entry first
        BookstackModel::createPipelineEntry($data, $boardId);
        logError('Created Bookstack pipeline entry for project ' . $projectId);

        // Try to find pulse ID
        $pulseId = self::findPulseIdFromPipeline($data);

        if (!$pulseId) {
            logError('No pulse ID found in pipeline event - using board items');
            $boardItems = self::getBoardItems($boardId);
            if (!empty($boardItems)) {
                $firstItem = $boardItems[0];
                logError("Using first board item ID: {$firstItem['id']} for pipeline status update");
                self::handlePipelineCase($data, $boardId, $firstItem['id'], $projectId);
            } else {
                logError("No items found on board $boardId - skipping Monday.com update");
            }
            return;
        }

        logError("Found pulse ID: $pulseId for pipeline event");
        self::handlePipelineCase($data, $boardId, $pulseId, $projectId);
    }

    private static function findPulseIdFromPipeline(array $data): ?string
    {
        // Try commit message first
        $commitTitle = $data['commit']['title'] ?? $data['object_attributes']['message'] ?? '';
        $pulseId = self::extractPulseIdFromMessage($commitTitle);
        if ($pulseId) {
            logError("Found pulse ID in commit title: $commitTitle");
            return $pulseId;
        }

        // Try branch name
        $ref = $data['object_attributes']['ref'] ?? '';
        $pulseId = self::extractPulseIdFromBranch($ref);
        if ($pulseId) {
            logError("Found pulse ID in branch: $ref");
            return $pulseId;
        }

        // For merge commits, try to extract from merge message
        if (strpos($commitTitle, 'Merge branch') !== false) {
            logError("Merge commit detected, trying alternative methods");
            if (preg_match("/Merge branch '([^']+)'/", $commitTitle, $matches)) {
                $sourceBranch = $matches[1];
                $pulseId = self::extractPulseIdFromBranch($sourceBranch);
                if ($pulseId) {
                    logError("Found pulse ID from merge source branch: $sourceBranch");
                    return $pulseId;
                }
            }
        }

        return null;
    }

    private static function extractPulseIdFromBranch(string $branch): ?string
    {
        $patterns = [
            '/feature\/(\d+)-/',
            '/bugfix\/(\d+)-/',
            '/hotfix\/(\d+)-/',
            '/task\/(\d+)-/',
            '/(\d+)-/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $branch, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    private static function extractPulseIdFromMessage(string $message): ?string
    {
        $patterns = [
            '/\[#(\d+)\]/',
            '/feature\/(\d+)-/',
            '/#(\d+)/',
            '/bugfix\/(\d+)-/',
            '/hotfix\/(\d+)-/',
            '/task\/(\d+)-/',
            '/ticket[_\s]*(\d+)/i',
            '/issue[_\s]*(\d+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    private static function getBoardItems(int $boardId): array
    {
        $query = [
            'query' => '
            query {
                boards(ids: [' . $boardId . ']) {
                    items_page {
                        items {
                            id
                            name
                        }
                    }
                }
            }'
        ];

        try {
            $response = Http::MondayPost(self::$url, json_encode($query), self::$api_key, true);
            if (!$response || isset($response['errors'])) {
                logError("Error getting board items: " . json_encode($response['errors'] ?? 'Empty response'));
                return [];
            }

            $items = $response['data']['boards'][0]['items_page']['items'] ?? [];
            logError("Found " . count($items) . " items on board $boardId");
            return $items;

        } catch (Exception $e) {
            logError("Failed to get board items: " . $e->getMessage());
            return [];
        }
    }

    private static function handlePushCase($data, $boardId, $pulseId, $project_id): void
    {
        // Get current release status before updating
        $currentStatus = self::getCurrentReleaseStatus($boardId, $pulseId, $project_id);

        // Update release status based on branch
        $newStatus = self::updateReleaseStatus($data, $boardId, $pulseId, $project_id);

        // Send Slack notification if status changed
        if ($currentStatus && $currentStatus !== $newStatus && $newStatus) {
            logError("Release status changed from '$currentStatus' to '$newStatus' - sending Slack notification");
            $projectName = $data['project']['name'] ?? 'Unknown Project';
            $itemName = self::getItemNameForSlack($pulseId);
            $branchName = str_replace('refs/heads/', '', $data['ref'] ?? '');
            $userName = $data['user_name'] ?? 'Unknown User'; // Get user from GitLab data
            self::sendReleaseSlackNotification($pulseId, $itemName, $branchName, $newStatus, $projectName, $boardId, $userName);
        } else {
            logError("No status change detected (was: '$currentStatus', new: '$newStatus') - no Slack notification");
        }

        API::setResult(true, "Processed push event successfully.");
    }

    private static function getCurrentReleaseStatus($boardId, $itemId, $projectId): ?string
    {
        $ticketLocationColumn = config['project_repository_details'][$projectId]['ticket_location'] ?? null;
        if (!$ticketLocationColumn) {
            return null;
        }

        $query = [
            'query' => '
                query {
                    items (ids: ["' . $itemId . '"]) {
                        column_values (ids: ["' . $ticketLocationColumn . '"]) {
                            text
                        }
                    }
                }'
        ];

        $response = Http::MondayPost(self::$url, json_encode($query), self::$api_key, true);

        if ($response && isset($response['data']['items'][0]['column_values'][0]['text'])) {
            return $response['data']['items'][0]['column_values'][0]['text'];
        }

        return null;
    }

    private static function updateReleaseStatus(array $data, int $boardId, string $pulseId, int $project_id): ?string
    {
        // FIXED: Map to actual Monday.com column values
        $releaseStatus = [
            'master' => 'In productie',
            'staging' => 'Staging',
            'develop' => 'Test',
            'other' => 'Lokaal'
        ];

        $ref = $data['ref'] ?? '';
        logError("Processing ref: " . $ref);

        $updatedValue = match ($ref) {
            'master', "refs/heads/master" => $releaseStatus['master'],
            'staging', "refs/heads/staging" => $releaseStatus['staging'],
            'develop', 'test', "refs/heads/develop" => $releaseStatus['develop'],
            default => $releaseStatus['other'],
        };

        $ticketLocationColumn = config['project_repository_details'][$project_id]['ticket_location'] ?? null;
        if (!$ticketLocationColumn) {
            logError("No ticket_location column configured for project $project_id");
            return null;
        }

        logError("Updating release status to: $updatedValue on column: $ticketLocationColumn");
        self::updateMondayColumn($boardId, $pulseId, $ticketLocationColumn, $updatedValue);

        return $updatedValue;
    }

    private static function handlePipelineCase($data, $monday_board_id, $main_item_id, $project_id): void
    {
        $build_status = $data['object_attributes']['status'] ?? 'unknown';

        // FIXED: Map pipeline status to actual Monday.com column values
        // Based on your error, available statuses are: Design, In productie, Staging, Ready for release, Test, Lokaal, Brancher
        $pipelineStatusMapping = [
            'success' => 'In productie',
            'failed' => 'Design',
            'running' => 'Test',
            'pending' => 'Design',
            'canceled' => 'Design',
        ];

        $newStatus = $pipelineStatusMapping[$build_status] ?? 'Design';
        logError("Pipeline status '$build_status' mapped to '$newStatus'");

        if (!$monday_board_id || !$main_item_id) {
            logError("Missing board ID or item ID for pipeline update");
            return;
        }

        // Get the correct pipeline status column
        $pipelineStatusColumn = config['project_repository_details'][$project_id]['pipeline_status'] ?? null;
        if (!$pipelineStatusColumn) {
            logError("No pipeline_status column configured for project $project_id");
            return;
        }

        logError("Using column ID: $pipelineStatusColumn for board: $monday_board_id");
        self::updateMondayColumn($monday_board_id, $main_item_id, $pipelineStatusColumn, $newStatus);

        // Send Slack notification for important pipeline status changes
        if (in_array($build_status, ['success', 'failed'])) {
            $projectName = $_POST['project']['name'] ?? 'Unknown Project';
            $itemName = self::getItemNameForSlack($main_item_id);
            $pipelineId = $data['object_attributes']['id'] ?? 'Unknown';
            $pipelineUrl = $data['object_attributes']['url'] ?? '';
            $userName = $data['user']['name'] ?? $data['commit']['author']['name'] ?? 'Unknown User'; // Get user from GitLab data
            self::sendPipelineSlackNotification($main_item_id, $itemName, $build_status, $projectName, $pipelineId, $pipelineUrl, $monday_board_id, $userName);
            logError("Pipeline Slack notification sent for status: $build_status");
        }

        logError("Pipeline status updated to '$newStatus'");
    }

    private static function updateMondayColumn(int $boardId, string $itemId, string $columnId, string $value): void
    {
        $mutation = [
            "query" => sprintf(
                'mutation {
                    change_column_value (
                        board_id: %d,
                        item_id: "%s",
                        column_id: "%s",
                        value: %s
                    ) {
                        id
                    }
                }',
                $boardId,
                $itemId,
                $columnId,
                json_encode(json_encode(["label" => $value]))
            )
        ];

        logError("Updating Monday.com: Board $boardId, Item $itemId, Column $columnId = $value");
        $response = Http::MondayPost(self::$url, json_encode($mutation), self::$api_key, true);

        if ($response === false) {
            logError("API request to Monday.com failed");
        } elseif (isset($response['errors'])) {
            logError("Monday.com API error: " . json_encode($response['errors']));
        } else {
            logError("Successfully updated Monday.com column");
        }
    }

    private static function sendReleaseSlackNotification(string $itemId, string $itemName, string $branchName, string $releaseStatus, string $projectName, int $boardId, string $userName): void
    {
        $slackWebhookUrl = config['slack_webhook_url'] ?? '';
        if (empty($slackWebhookUrl)) {
            logError("Slack webhook URL not configured");
            return;
        }

        $branchEmoji = match($branchName) {
            'master' => 'in productie',
            'staging' => 'staging',
            'develop', 'test' => '',
            default => 'other',
        };

        $mondayItemUrl = "https://etales.monday.com/boards/{$boardId}/pulses/{$itemId}";

        $message = "{$branchEmoji} **Release Status Update** by  *{$userName}* for *{$projectName}*\n";
        $message .= "Item: *{$itemName}* (<{$mondayItemUrl}| {$itemId}>)\n";
        $message .= "Branch: *{$branchName}*\n";
        $message .= "Status: *{$releaseStatus}*\n";
        $message .= "<@U06DQH4L2U8>";

        self::sendSlackMessage($slackWebhookUrl, $message, "release");
    }

    private static function sendPipelineSlackNotification(string $itemId, string $itemName, string $pipelineStatus, string $projectName, string $pipelineId, string $pipelineUrl, int $boardId, string $userName): void
    {
        $slackWebhookUrl = config['slack_webhook_url'] ?? '';
        if (empty($slackWebhookUrl)) {
            logError("Slack webhook URL not configured");
            return;
        }

        $statusEmoji = match($pipelineStatus) {
            'success' => 'success',
            'failed' => 'failed',
            'running' => 'running',
            default => 'default',
        };

        $mondayItemUrl = "https://etales.monday.com/boards/{$boardId}/pulses/{$itemId}";

        $message = "{$statusEmoji} **Pipeline Status Update** by  *{$userName}* for *{$projectName}*\n";
        $message .= " Item: *{$itemName}* (<{$mondayItemUrl}|{$itemId}>)\n";
        $message .= " Pipeline: *" . ucfirst($pipelineStatus) . "*";
        if (!empty($pipelineUrl)) {
            $message .= " (<{$pipelineUrl}|Pipeline #{$pipelineId}>)\n";
        } else {
            $message .= "\n";
        }
        $message .= " <@U06DQH4L2U8>";

        self::sendSlackMessage($slackWebhookUrl, $message, "pipeline");
    }

    private static function sendSlackMessage(string $webhookUrl, string $message, string $type): void
    {
        $slackPayload = ['text' => $message];

        $ch = curl_init($webhookUrl);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($slackPayload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["Content-Type: application/json"]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === 'ok' && $httpCode === 200) {
            logError("$type Slack notification sent successfully");
        } else {
            logError("Failed to send $type Slack notification. Response: '$result', HTTP Code: $httpCode");
        }
    }

    private static function getItemNameForSlack(string $itemId): string
    {
        $query = [
            'query' => '
            query {
                items(ids: ["' . $itemId . '"]) {
                    name
                }
            }'
        ];

        try {
            $response = Http::MondayPost(self::$url, json_encode($query), self::$api_key, true);
            if ($response && isset($response['data']['items'][0]['name'])) {
                return $response['data']['items'][0]['name'];
            }
        } catch (Exception $e) {
            logError("Failed to get item name: " . $e->getMessage());
        }

        return 'Unknown Item';
    }
}