<?php

use App\Http\Controllers\ChangeLogController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectAttachmentController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\TaskAttachmentController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\NotificationsController;
use App\Http\Controllers\OtherLinksController;
use App\Http\Controllers\ProjectTemplateController;
use App\Http\Controllers\ScheduledProjectController;

Route::middleware('auth')->group(function () {
    Route::get('/notifications/feed', [NotificationsController::class, 'feed'])->name('notifications.feed');
    Route::get('/other-links', [OtherLinksController::class, 'index'])->name('other.links');
    Route::get('/other-links/{path}', [OtherLinksController::class, 'show'])->name('other.links.link')->where('path', '.+');

    Route::get('/', [DashboardController::class, 'day'])->name('dashboard');
    Route::get('/today', [DashboardController::class, 'day'])->name('today');
    Route::get('/overdue', [DashboardController::class, 'overdue'])->name('overdue');
    Route::get('/overdue/export-markdown', [DashboardController::class, 'exportOverdueMarkdown'])->name('overdue.export-markdown');
    Route::get('/inbox', [DashboardController::class, 'inbox'])->name('inbox'); // kept for bookmarks
    Route::get('/all-tasks', [DashboardController::class, 'all'])->name('all-tasks');
    Route::get('/undated', [DashboardController::class, 'undated'])->name('undated');
    Route::get('/calendar', [DashboardController::class, 'calendar'])->name('calendar');
    Route::get('/day', [DashboardController::class, 'day'])->name('day');
    Route::get('/day/export-markdown', [DashboardController::class, 'exportDayMarkdown'])->name('day.export-markdown');
    Route::get('/day/export-pdf', [DashboardController::class, 'exportDayPdf'])->name('day.export-pdf');
    Route::get('/day/export-png', [DashboardController::class, 'exportDayPng'])->name('day.export-png');
    Route::get('/day/completed-tasks', [DashboardController::class, 'dayCompletedTasks'])->name('day.completedTasks');
    Route::get('/day/archived-tasks', [DashboardController::class, 'dayArchivedTasks'])->name('day.archivedTasks');

    // /tasks index is retired — route removed to prevent access, controller code left intact
    Route::get('/tasks/preview-quick-add', [TaskController::class, 'previewQuickAdd'])->name('tasks.previewQuickAdd');
    Route::post('/tasks/parse-date', [TaskController::class, 'parseDate'])->name('tasks.parseDate');
    Route::resource('tasks', TaskController::class)->except(['index']);
    Route::get('/tasks/{task}/panel', [TaskController::class, 'panel'])->name('tasks.panel');
    Route::post('/tasks/{task}/update-field', [TaskController::class, 'updateField'])->name('tasks.updateField');
    Route::post('/tasks/bulk-update', [TaskController::class, 'bulkUpdate'])->name('tasks.bulkUpdate');
    Route::post('/tasks/reorder', [TaskController::class, 'reorder'])->name('tasks.reorder');
    Route::post('/tasks/{task}/duplicate', [TaskController::class, 'duplicate'])->name('tasks.duplicate');
    Route::get('/tasks/{task}/row-html', [TaskController::class, 'rowHtml'])->name('tasks.rowHtml');

    Route::get('/projects/inactive', [ProjectController::class, 'inactive'])->name('projects.inactive');
    Route::resource('projects', ProjectController::class)->except(['edit', 'update']);
    Route::post('/projects/{project}/duplicate', [ProjectController::class, 'duplicate'])->name('projects.duplicate');
    Route::post('/projects/{project}/reorder-tasks', [ProjectController::class, 'reorderTasks'])->name('projects.reorderTasks');
    Route::get('/projects/{project}/completed-tasks', [ProjectController::class, 'completedTasks'])->name('projects.completedTasks');
    Route::get('/projects/{project}/archived-tasks', [ProjectController::class, 'archivedTasks'])->name('projects.archivedTasks');
    Route::post('/projects/{project}/update-field', [ProjectController::class, 'updateField'])->name('projects.updateField');
    Route::post('/projects/{project}/set-default', [ProjectController::class, 'setDefault'])->name('projects.setDefault');
    Route::post('/projects/{project}/toggle-heart', [ProjectController::class, 'toggleHeart'])->name('projects.toggleHeart');
    Route::post('/projects/{project}/reminders', [ProjectController::class, 'storeReminder'])->name('projects.reminders.store');
    Route::post('/projects/{project}/reminders/{reminder}/dismiss', [ProjectController::class, 'dismissReminder'])->name('projects.reminders.dismiss');
    Route::delete('/projects/{project}/reminders/{reminder}', [ProjectController::class, 'destroyReminder'])->name('projects.reminders.destroy');
    Route::post('/projects/{project}/status-logs', [ProjectController::class, 'storeStatusLog'])->name('projects.statusLogs.store');
    Route::delete('/projects/{project}/status-logs/{statusLog}', [ProjectController::class, 'destroyStatusLog'])->name('projects.statusLogs.destroy');
    Route::post('/projects/{project}/attachments', [ProjectAttachmentController::class, 'store'])->name('projects.attachments.store');
    Route::get('/projects/{project}/attachments/{attachment}', [ProjectAttachmentController::class, 'view'])->name('projects.attachments.view');
    Route::get('/projects/{project}/attachments/{attachment}/download', [ProjectAttachmentController::class, 'download'])->name('projects.attachments.download');
    Route::delete('/projects/{project}/attachments/{attachment}', [ProjectAttachmentController::class, 'destroy'])->name('projects.attachments.destroy');
    Route::get('/projects/{project}/background', [ProjectController::class, 'showBackground'])->name('projects.background');
    Route::post('/projects/{project}/background', [ProjectController::class, 'uploadBackground'])->name('projects.background.upload');
    Route::delete('/projects/{project}/background', [ProjectController::class, 'removeBackground'])->name('projects.background.remove');
    Route::resource('tags', TagController::class)->except(['edit', 'update']);
    Route::post('/tags/{tag}/update-field', [TagController::class, 'updateField'])->name('tags.updateField');
    Route::post('/tags/{tag}/archive', [TagController::class, 'archive'])->name('tags.archive');
    Route::post('/tags/{tag}/unarchive', [TagController::class, 'unarchive'])->name('tags.unarchive');
    Route::post('/tags/{tag}/reorder-tasks', [TagController::class, 'reorderTasks'])->name('tags.reorderTasks');
    Route::get('/tags/{tag}/completed-tasks', [TagController::class, 'completedTasks'])->name('tags.completedTasks');
    Route::get('/tags/{tag}/archived-tasks', [TagController::class, 'archivedTasks'])->name('tags.archivedTasks');
    Route::get('/tags/{tag}/export-markdown', [TagController::class, 'exportMarkdown'])->name('tags.export-markdown');
    Route::post('/tags/quick-create', [TagController::class, 'quickStore'])->name('tags.quickStore');

    Route::post('/tasks/{task}/comments', [CommentController::class, 'store'])->name('comments.store');
    Route::delete('/tasks/{task}/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
    Route::get('/tasks/{task}/comments/{comment}/attachments/{attachment}/download', [CommentController::class, 'download'])->name('comments.download');
    Route::get('/tasks/{task}/comments/{comment}/attachments/{attachment}/view', [CommentController::class, 'view'])->name('comments.view');

    Route::post('/tasks/{task}/attachments', [TaskAttachmentController::class, 'store'])->name('attachments.store');
    Route::delete('/tasks/{task}/attachments/{attachment}', [TaskAttachmentController::class, 'destroy'])->name('attachments.destroy');
    Route::get('/tasks/{task}/attachments/{attachment}/download', [TaskAttachmentController::class, 'download'])->name('attachments.download');
    Route::get('/tasks/{task}/attachments/{attachment}/view', [TaskAttachmentController::class, 'view'])->name('attachments.view');

    Route::get('/search', [SearchController::class, 'index'])->name('search');
    Route::get('/search/more', [SearchController::class, 'more'])->name('search.more');
    Route::get('/search/parse-tokens', [SearchController::class, 'parseTokens'])->name('search.parseTokens');

    Route::get('/changelogs/task/{task}', [ChangeLogController::class, 'task'])->name('changelogs.task');
    Route::get('/changelogs/project/{project}', [ChangeLogController::class, 'project'])->name('changelogs.project');
    Route::get('/changelogs/tag/{tag}', [ChangeLogController::class, 'tag'])->name('changelogs.tag');
    Route::get('/changelogs/user', [ChangeLogController::class, 'user'])->name('changelogs.user');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/email-preferences', [ProfileController::class, 'updateEmailPreferences'])->name('profile.email-preferences.update');
    Route::patch('/profile/day-preferences', [ProfileController::class, 'updateDayPreferences'])->name('profile.day-preferences.update');
    Route::post('/profile/image', [ProfileController::class, 'updateImage'])->name('profile.image.update');
    Route::delete('/profile/image', [ProfileController::class, 'destroyImage'])->name('profile.image.destroy');
    Route::delete('/profile/sessions', [ProfileController::class, 'destroySessions'])->name('profile.sessions.destroy');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/profile-image/{user}', [ProfileController::class, 'showImage'])->name('profile.image.show');

    Route::get('/templates', [ProjectTemplateController::class, 'index'])->name('templates.index');
    Route::get('/templates/create', [ProjectTemplateController::class, 'create'])->name('templates.create');
    Route::post('/templates', [ProjectTemplateController::class, 'storeNew'])->name('templates.storeNew');
    Route::post('/projects/{project}/save-as-template', [ProjectTemplateController::class, 'store'])->name('templates.store');
    Route::post('/templates/import-zip', [ProjectTemplateController::class, 'importZip'])->name('templates.importZip');
    Route::get('/templates/{template}/download', [ProjectTemplateController::class, 'download'])->name('templates.download');
    Route::post('/templates/{template}/create-project', [ProjectTemplateController::class, 'createFromTemplate'])->name('templates.createFromTemplate');
    Route::patch('/templates/{template}/visibility', [ProjectTemplateController::class, 'toggleVisibility'])->name('templates.toggleVisibility');
    Route::delete('/templates/{template}', [ProjectTemplateController::class, 'destroy'])->name('templates.destroy');

    Route::get('/scheduled-projects', [ScheduledProjectController::class, 'index'])->name('scheduled-projects.index');
    Route::patch('/scheduled-projects/{scheduledProject}', [ScheduledProjectController::class, 'update'])->name('scheduled-projects.update');
    Route::post('/scheduled-projects/{scheduledProject}/create-now', [ScheduledProjectController::class, 'createNow'])->name('scheduled-projects.create-now');
    Route::delete('/scheduled-projects/{scheduledProject}', [ScheduledProjectController::class, 'destroy'])->name('scheduled-projects.destroy');

    Route::get('/project-reminders', [ProjectController::class, 'remindersIndex'])->name('projects.reminders.index');

    Route::get('/export', [DataExportController::class, 'exportAll'])->name('export.all');
    // TODO: importAll is disabled — the ID-based upsert has no ownership checks, so importing
    // into an account that already has data (e.g. a shared server) can silently overwrite
    // other users' records. Needs ID remapping before it's safe to re-enable.
    // Route::post('/import', [DataExportController::class, 'importAll'])->name('import.all');

    Route::get('/projects/{project}/export-template', [DataExportController::class, 'exportProjectTemplate'])->name('projects.export-template');
    Route::get('/projects/{project}/export-markdown', [DataExportController::class, 'exportMarkdown'])->name('projects.export-markdown');
    Route::post('/projects/import-template', [DataExportController::class, 'importProjectTemplate'])->name('projects.import-template');
    Route::post('/projects/create-from-markdown', [DataExportController::class, 'createFromMarkdown'])->name('projects.create-from-markdown');
    Route::get('/projects/{project}/import-markdown', [DataExportController::class, 'importMarkdownForm'])->name('projects.import-markdown');
    Route::post('/projects/{project}/import-markdown', [DataExportController::class, 'importMarkdownPreview'])->name('projects.import-markdown.preview');
    Route::post('/projects/{project}/import-markdown/apply', [DataExportController::class, 'importMarkdownApply'])->name('projects.import-markdown.apply');
});

// Client-side heartbeat (see the end of layouts/app.blade.php). Polled while the tab is visible.
// Returns 200 {"ok":true,"unread":N} when authenticated — N drives the notification bell's badge —
// and 401 {"ok":false} otherwise. Read-only: never marks notifications seen, so any number of open
// tabs can poll it without stepping on each other.
// Must be outside the auth middleware group so it returns JSON instead of redirecting.
Route::get('/auth/check', function () {
    return auth()->check()
        ? response()->json(['ok' => true, 'unread' => NotificationsController::unreadCount()])
        : response()->json(['ok' => false], 401);
})->name('auth.check');

require __DIR__.'/auth.php';
