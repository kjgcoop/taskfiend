{{-- Project details side panel, opened by "Details" in the three-dot menu.
     Only included for people who may see it (Project::detailsViewableBy). --}}
@php
    $isOwner = $project->user_id === Auth::id();
    $canEditContent = $project->contentEditableBy(Auth::id());
    $isInactive = in_array($project->status, ['done', 'archived']);

    // Only what this viewer may change. The order matters: saving goes field by
    // field, and nothing but the status can be saved once a project is inactive.
    $detailFields = [];
    if ($canEditContent && $isOwner) {
        $detailFields['name'] = $project->name;
    }
    if ($canEditContent) {
        $detailFields['description'] = $project->description ?? '';
    }
    if ($isOwner) {
        $detailFields['status'] = $project->status;
    }
    if ($isOwner && !$isInactive) {
        $detailFields['end_date'] = $project->end_date ? $project->end_date->format('Y-m-d') : '';
        $detailFields['auto_close_action'] = $project->auto_close_action ?? 'archived';
        $detailFields['assignee_ids'] = $project->assignees->pluck('id')->toArray();
    }

    $inputClass = 'w-full rounded-md bg-gray-700 border-gray-600 text-gray-100 placeholder-gray-500 shadow-sm focus:border-blue-500 focus:ring-blue-500 px-3 py-2 text-sm';
    $labelClass = 'block text-sm font-medium text-gray-400 mb-1';
@endphp

<div id="project-details-panel"
     x-data="projectEditor"
     data-project-id="{{ $project->id }}"
     x-show="showDetails" x-cloak
     @open-project-details.window="openDetails()"
     @keydown.escape.window="escapePressed()"
     class="fixed inset-0 z-50 flex justify-end">

    <div class="absolute inset-0 bg-black/60" @click="requestClose()"></div>

    <div class="relative z-10 flex flex-col w-[90vw] max-w-[90vw] h-full bg-gray-900 border-l border-gray-700 shadow-2xl">
        <div class="flex-shrink-0 flex justify-between items-center px-6 py-4 border-b border-gray-700">
            <h3 class="text-gray-100 font-semibold text-lg">Project Details</h3>
            <button type="button" @click="requestClose()" title="Close" class="text-gray-400 hover:text-gray-100">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="flex-1 min-h-0 overflow-y-auto p-6">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">

                {{-- Main column --}}
                <div class="lg:col-span-2 space-y-6 min-w-0">
                    <div>
                        <label class="{{ $labelClass }}" for="project-details-name">Project Name</label>
                        @if(array_key_exists('name', $detailFields))
                            <input id="project-details-name" type="text" x-model="fields.name"
                                   @keydown.enter="saveAll()" class="{{ $inputClass }}">
                        @else
                            <p class="text-gray-100">{{ $project->name }}</p>
                        @endif
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-sm font-medium text-gray-400">Description</span>
                            @if($canEditContent)
                                <button type="button" id="project-description-edit"
                                        x-show="!editingDescription" @click="editDescription()"
                                        class="text-sm text-blue-400 hover:text-blue-300">
                                    <span x-text="original.description ? 'Edit' : 'Add Description'">{{ $project->description ? 'Edit' : 'Add Description' }}</span>
                                </button>
                                <button type="button" x-show="editingDescription" x-cloak @click="cancelDescription()"
                                        class="text-sm text-gray-400 hover:text-gray-200">
                                    Cancel Edit
                                </button>
                            @endif
                        </div>

                        <div x-show="!editingDescription" x-ref="descriptionView" class="markdown-body text-gray-300 bg-gray-800 border border-gray-700 rounded-md p-4 break-words">
                            @if($project->description)
                                {!! render_body($project->description) !!}
                            @else
                                <p class="text-gray-500 italic">No description</p>
                            @endif
                        </div>

                        @if($canEditContent)
                            <div x-show="editingDescription" x-cloak>
                                <textarea id="project-details-description" x-ref="description" x-model="fields.description"
                                          rows="20" @keydown.ctrl.enter="saveAll()" @keydown.meta.enter="saveAll()"
                                          class="{{ $inputClass }} resize-y"
                                          placeholder="Add a description..."></textarea>
                                <p class="mt-1 text-xs text-gray-500">Markdown is supported. Ctrl+Enter to save.</p>

                                <div x-show="hasConflict" x-cloak class="mt-3">
                                    <span class="{{ $labelClass }}">Their Version</span>
                                    <pre x-text="theirDescription" class="whitespace-pre-wrap break-words max-h-60 overflow-y-auto text-sm text-gray-300 bg-gray-800 border border-yellow-700 rounded-md p-3"></pre>
                                </div>
                            </div>
                        @endif
                    </div>

                    <div data-project-attachments>
                        <span class="{{ $labelClass }}">Attachments</span>
                        <p x-show="attachments.length === 0" class="text-sm text-gray-500 italic">No attachments.</p>
                        <ul class="space-y-2">
                            <template x-for="attachment in attachments" :key="attachment.id">
                                <li class="flex items-center justify-between gap-3 bg-gray-800 border border-gray-700 rounded-md px-3 py-2">
                                    <div class="min-w-0">
                                        <a :href="attachment.url" x-text="attachment.name" target="_blank" rel="noopener"
                                           class="block text-sm text-blue-400 hover:text-blue-300 break-all"></a>
                                        <span class="text-xs text-gray-500" x-text="attachment.details"></span>
                                    </div>
                                    @if($canEditContent)
                                        <button type="button" @click="deleteAttachment(attachment)"
                                                class="flex-shrink-0 text-sm text-red-400 hover:text-red-300">Delete</button>
                                    @endif
                                </li>
                            </template>
                        </ul>
                        @if($canEditContent)
                            <div class="mt-2">
                                <input id="project-details-attachments" type="file" multiple
                                       @change="uploadAttachments($event)" :disabled="uploading"
                                       class="block w-full text-sm text-gray-400 file:mr-3 file:py-1.5 file:px-3 file:rounded file:border-0 file:text-xs file:font-semibold file:bg-gray-700 file:text-gray-100 hover:file:bg-gray-600">
                                <p x-show="uploading" x-cloak class="mt-1 text-xs text-gray-400">Uploading...</p>
                                <p class="mt-1 text-xs text-gray-500">Files upload as soon as you choose them. Max {{ config('taskfiend.max_file_size') }} each.</p>
                                <p x-show="attachmentError" x-cloak x-text="attachmentError" class="mt-1 text-sm text-red-400"></p>
                            </div>
                        @endif
                    </div>

                    <div>
                        <span class="{{ $labelClass }}">Linked Tasks</span>
                        @if($linkedTasks->isEmpty())
                            <p class="text-sm text-gray-500 italic">No tasks link to this project.</p>
                        @else
                            <ul class="space-y-1">
                                @foreach($linkedTasks as $linked)
                                    <li class="text-sm">
                                        <a href="{{ route('tasks.show', $linked) }}" data-linked-task="{{ $linked->id }}"
                                           @click.prevent="openTask({{ $linked->id }})"
                                           class="{{ $linked->status === 'incomplete' ? 'text-blue-400 hover:text-blue-300' : 'text-gray-500 hover:text-gray-300' }}">{{ $linked->name }}</a>
                                        @if($linked->status !== 'incomplete')
                                            <span class="text-xs text-gray-500">({{ ucfirst($linked->status) }})</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>

                {{-- Side column --}}
                <div class="space-y-5 min-w-0">
                    <div>
                        <label class="{{ $labelClass }}" for="project-details-status">Status</label>
                        @if(array_key_exists('status', $detailFields))
                            <select id="project-details-status" x-model="fields.status" class="{{ $inputClass }}">
                                <option value="incomplete">Incomplete</option>
                                <option value="done">Done</option>
                                <option value="archived">Archived</option>
                            </select>
                        @else
                            <p class="text-sm text-gray-300">{{ ucfirst($project->status) }}</p>
                        @endif
                    </div>

                    <div>
                        <label class="{{ $labelClass }}" for="project-details-end-date">End Date</label>
                        @if(array_key_exists('end_date', $detailFields))
                            <input id="project-details-end-date" type="date" x-model="fields.end_date" class="{{ $inputClass }}">
                        @else
                            <p class="text-sm text-gray-300">{{ $project->end_date ? $project->end_date->format('l, F j, Y') : 'None' }}</p>
                        @endif
                    </div>

                    <div>
                        <label class="{{ $labelClass }}" for="project-details-auto-close">When End Date Passes</label>
                        @if(array_key_exists('auto_close_action', $detailFields))
                            <select id="project-details-auto-close" x-model="fields.auto_close_action" class="{{ $inputClass }}">
                                <option value="archived">Archive the project</option>
                                <option value="done">Mark the project as done</option>
                            </select>
                        @else
                            <p class="text-sm text-gray-300">{{ $project->auto_close_action === 'done' ? 'Mark as done' : 'Archive' }}</p>
                        @endif
                    </div>

                    <div>
                        <span class="{{ $labelClass }}">Assigned To</span>
                        @if(array_key_exists('assignee_ids', $detailFields))
                            <div class="space-y-2 max-h-48 overflow-y-auto border border-gray-600 bg-[#101010] rounded p-3">
                                @foreach($users as $user)
                                    <label class="flex items-center {{ $user->id === $project->user_id ? 'opacity-50 cursor-not-allowed' : '' }}">
                                        <input type="checkbox" value="{{ $user->id }}" x-model="fields.assignee_ids"
                                               class="rounded border-gray-600 bg-gray-700 text-blue-600 focus:ring-blue-500"
                                               {{ $user->id === $project->user_id ? 'disabled' : '' }}>
                                        <span class="ml-2 text-sm text-gray-300 break-all">{{ $user->name }} ({{ $user->email }})</span>
                                    </label>
                                @endforeach
                            </div>
                        @else
                            @forelse($project->assignees as $assignee)
                                <p class="text-sm text-gray-300">{{ $assignee->name }}</p>
                            @empty
                                <p class="text-sm text-gray-500 italic">No assignees</p>
                            @endforelse
                        @endif
                    </div>

                    <div data-task-only-people x-show="people.length > 0" x-cloak>
                        <span class="{{ $labelClass }}">Also Assigned to Tasks</span>
                        <template x-for="person in people" :key="person.id">
                            <p class="text-sm text-gray-300">
                                <span x-text="person.name"></span>
                                <span class="text-gray-500" x-text="'(' + person.tasks + ')'"></span>
                            </p>
                        </template>
                    </div>

                    @if($isOwner && !$isInactive)
                        <div>
                            <span class="{{ $labelClass }}">Background Image</span>
                            <img x-show="backgroundUrl" x-cloak :src="backgroundUrl" alt="Project background"
                                 class="rounded-md border border-gray-600 mb-2 h-20 w-auto">
                            <div class="flex items-center gap-3">
                                <label class="text-sm text-gray-400 hover:text-gray-200 underline cursor-pointer">
                                    <span x-text="backgroundUrl ? 'Replace' : 'Add background image'"></span>
                                    <input id="project-details-background" type="file" class="hidden"
                                           @change="uploadBackground($event)"
                                           accept="image/jpeg,image/png,image/webp,image/gif,image/avif,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.gif,.avif,.heic,.heif">
                                </label>
                                <button type="button" x-show="backgroundUrl" x-cloak @click="removeBackground()"
                                        class="text-sm text-red-400 hover:text-red-300 underline">Remove</button>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">JPG, PNG, WebP, GIF, AVIF, HEIC &mdash; max 20 MB</p>
                        </div>
                    @endif

                    <div>
                        <span class="{{ $labelClass }}">Created By</span>
                        <p class="text-sm text-gray-300">{{ $project->creator->name }}</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="flex-shrink-0 border-t border-gray-700 px-6 py-3">
            <div x-show="fieldError" x-cloak class="mb-3 p-3 bg-red-900/50 border border-red-700 rounded text-sm text-red-300" x-text="fieldError"></div>
            <div class="flex justify-end items-center gap-2">
                <span x-show="justSaved && !isDirty()" x-cloak role="status" class="mr-2 text-sm text-green-400">Saved</span>
                <button type="button" @click="requestClose()"
                        class="px-4 py-2 bg-gray-700 hover:bg-gray-600 text-gray-300 rounded text-sm">
                    Close
                </button>
                @if($detailFields)
                    <button type="button" id="project-details-save" @click="saveAll()" :disabled="saving"
                            class="px-4 py-2 bg-blue-600 text-white text-sm rounded hover:bg-blue-700 disabled:opacity-50">
                        <span x-text="saving ? 'Saving...' : 'Save'"></span>
                    </button>
                @endif
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ csp_nonce() }}">
    document.addEventListener('alpine:init', () => {
        Alpine.data('projectEditor', function () {
            const copy = value => JSON.parse(JSON.stringify(value));
            const comparable = value => JSON.stringify(
                Array.isArray(value) ? value.map(String).sort() : String(value ?? '').replace(/\r\n/g, '\n')
            );

            return {
                projectId: 0,
                showDetails: false,
                editingDescription: false,
                hasConflict: false,
                theirDescription: '',
                fieldError: null,
                saving: false,
                justSaved: false,
                hasSavedChanges: false,
                people: @js($peopleRows),
                backgroundUrl: @js($backgroundUrl),
                attachments: @js($attachments),
                attachmentError: null,
                uploading: false,
                fields: @js((object) $detailFields),
                original: {},

                init() {
                    this.projectId = parseInt(this.$el.dataset.projectId) || 0;
                    this.original = copy(this.fields);
                    // Set by saveAll() when a status change had to reload the page.
                    if (sessionStorage.getItem('reopenProjectDetails') === String(this.projectId)) {
                        sessionStorage.removeItem('reopenProjectDetails');
                        this.showDetails = true;
                    }
                    // Covers leaving the page by a link, reload or closed tab.
                    window.addEventListener('beforeunload', event => {
                        if (this.isDirty()) {
                            event.preventDefault();
                            event.returnValue = '';
                        }
                    });
                },

                fieldChanged(field) {
                    return comparable(this.fields[field]) !== comparable(this.original[field]);
                },

                isDirty() {
                    return Object.keys(this.fields).some(field => this.fieldChanged(field));
                },

                openDetails() { this.showDetails = true; },

                // The task panel can be open on top of this one, and Escape is for it then.
                escapePressed() {
                    const taskPanel = document.getElementById('task-panel-overlay');
                    if (this.showDetails && !(taskPanel && taskPanel.style.display !== 'none')) {
                        this.requestClose();
                    }
                },

                requestClose() {
                    if (this.saving) return;
                    if (this.isDirty() && !window.confirm('Are you sure? Your unsaved changes will be lost.')) return;
                    this.close();
                },

                close() {
                    this.fields = copy(this.original);
                    this.editingDescription = false;
                    this.hasConflict = false;
                    this.fieldError = null;
                    this.justSaved = false;
                    this.showDetails = false;
                    // The rest of the page (header, badges, banners, backdrop) comes
                    // from the server, so reload to show saved changes, but only once
                    // the panel is out of the way.
                    if (this.hasSavedChanges) {
                        window.location.reload();
                    }
                },

                editDescription() {
                    this.editingDescription = true;
                    this.$nextTick(() => requestAnimationFrame(() => this.$refs.description.focus()));
                },

                cancelDescription() {
                    if (this.fieldChanged('description')
                        && !window.confirm('Are you sure? Your changes to the description will be lost.')) return;
                    this.fields.description = this.original.description;
                    this.editingDescription = false;
                    this.hasConflict = false;
                },

                openTask(taskId) { window.openTaskPanel(taskId); },

                async send(url, formData) {
                    formData.append('_token', document.querySelector('meta[name="csrf-token"]').content);
                    const response = await fetch(url, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json' },
                        body: formData,
                    });
                    return response.json();
                },

                postField(field) {
                    const formData = new FormData();
                    formData.append('field', field);
                    if (Array.isArray(this.fields[field])) {
                        this.fields[field].forEach(value => formData.append(field + '[]', value));
                    } else {
                        formData.append('value', this.fields[field]);
                    }
                    if (field === 'description') {
                        formData.append('original', this.original.description);
                    }
                    return this.send(`/projects/${this.projectId}/update-field`, formData);
                },

                // One Save button for the panel: one request per changed field (the
                // endpoint takes one at a time). The panel stays open afterwards.
                async saveAll() {
                    if (this.saving) return;
                    this.fieldError = null;
                    this.hasConflict = false;
                    this.justSaved = false;
                    this.saving = true;
                    const errors = [];
                    let statusChanged = false;

                    for (const field of Object.keys(this.fields).filter(f => this.fieldChanged(f))) {
                        // Typed text is kept on failure; pickers go back to what's saved.
                        const keepOnError = field === 'name' || field === 'description';
                        try {
                            const data = await this.postField(field);
                            if (data.success) {
                                this.original[field] = copy(this.fields[field]);
                                this.hasSavedChanges = true;
                                this.showSaved(field, data);
                                statusChanged = statusChanged || field === 'status';
                                continue;
                            }
                            if (data.conflict) {
                                // Saving again now means "replace their version".
                                this.hasConflict = true;
                                this.theirDescription = data.current;
                                this.original.description = data.current;
                            }
                            errors.push(data.message || `Failed to update ${field}.`);
                        } catch (error) {
                            console.error('Error saving field:', field, error);
                            errors.push(`An error occurred while saving ${field}.`);
                        }
                        if (!keepOnError) {
                            this.fields[field] = copy(this.original[field]);
                        }
                    }

                    if (errors.length > 0) {
                        this.saving = false;
                        this.fieldError = errors.join(' ');
                    } else if (statusChanged) {
                        // Status decides what the panel lets you edit, so it has to
                        // be rebuilt: reload and come straight back to it.
                        sessionStorage.setItem('reopenProjectDetails', String(this.projectId));
                        window.location.reload();
                    } else {
                        this.saving = false;
                        this.justSaved = true;
                    }
                },

                // Update the parts of the panel the server rendered for the old value.
                showSaved(field, data) {
                    if (field === 'description') {
                        this.editingDescription = false;
                        // Rendered by render_body(), which escapes any HTML typed in.
                        this.$refs.descriptionView.innerHTML = data.html
                            || '<p class="text-gray-500 italic">No description</p>';
                    }
                    if (field === 'assignee_ids') {
                        this.people = data.people;
                    }
                },

                async changeAttachments(url, formData) {
                    this.attachmentError = null;
                    try {
                        const data = await this.send(url, formData);
                        if (data.success) {
                            this.attachments = data.attachments;
                        } else {
                            this.attachmentError = data.message || 'Could not change the attachments.';
                        }
                    } catch (error) {
                        console.error('Attachment error:', error);
                        this.attachmentError = 'Could not change the attachments. The files may be too large.';
                    }
                },

                async uploadAttachments(event) {
                    if (event.target.files.length === 0) return;
                    const formData = new FormData();
                    Array.from(event.target.files).forEach(file => formData.append('attachments[]', file));
                    this.uploading = true;
                    await this.changeAttachments(`/projects/${this.projectId}/attachments`, formData);
                    this.uploading = false;
                    event.target.value = '';
                },

                deleteAttachment(attachment) {
                    if (!window.confirm(`Delete "${attachment.name}"? This can't be undone.`)) return;
                    const formData = new FormData();
                    formData.append('_method', 'DELETE');
                    return this.changeAttachments(`/projects/${this.projectId}/attachments/${attachment.id}`, formData);
                },

                async changeBackground(formData) {
                    this.fieldError = null;
                    try {
                        const data = await this.send(`/projects/${this.projectId}/background`, formData);
                        if (data.success) {
                            this.backgroundUrl = data.url;
                            this.hasSavedChanges = true;
                        } else {
                            this.fieldError = data.message || 'Could not change the background image.';
                        }
                    } catch (error) {
                        console.error('Background image error:', error);
                        this.fieldError = 'Could not change the background image. The file may be too large.';
                    }
                },

                async uploadBackground(event) {
                    const file = event.target.files[0];
                    if (!file) return;
                    const formData = new FormData();
                    formData.append('background_image', file);
                    await this.changeBackground(formData);
                    event.target.value = '';
                },

                removeBackground() {
                    const formData = new FormData();
                    formData.append('_method', 'DELETE');
                    return this.changeBackground(formData);
                },
            };
        });
    });
</script>
@endpush
