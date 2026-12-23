<?php

return [

    /*
     * The AI run log: every model call a host application recorded, newest
     * first, read-only. Retention is the prune command's job.
     */
    'navigation_label' => 'AI runs',
    'model_label' => 'AI run',
    'plural_model_label' => 'AI runs',

    'columns' => [
        'started_at' => 'Started',
        'finished_at' => 'Finished',
        'feature' => 'Feature',
        'source' => 'Prompt source',
        'status' => 'Status',
        'team' => 'Team',
        'subject' => 'Subject',
        'provider' => 'Provider',
        'model' => 'Model',
        'attempts_count' => 'Attempts',
        'input_tokens' => 'Input tokens',
        'output_tokens' => 'Output tokens',
        'cache_read_tokens' => 'Cache read tokens',
        'cache_write_tokens' => 'Cache write tokens',
        'reasoning_tokens' => 'Reasoning tokens',
        'cost_usd' => 'Cost (USD)',
        'cost_source' => 'Cost source',
        'duration_ms' => 'Duration (ms)',
        'error_class' => 'Error class',
        'prompt_hash' => 'Prompt hash',
        'settings_hash' => 'Settings hash',
        'source_run_id' => 'Reused run',
    ],

    'statuses' => [
        'running' => 'Running',
        'succeeded' => 'Succeeded',
        'failed' => 'Failed',
        'cache_hit' => 'Cache hit',
        'abandoned' => 'Abandoned',
    ],

    'sources' => [
        'code' => 'Code',
        'override' => 'Override',
        'preview' => 'Preview',
    ],

    'filters' => [
        'feature' => 'Feature',
        'status' => 'Status',
        'team' => 'Team',
        'started_from' => 'From',
        'started_until' => 'Until',
    ],

    'view' => [
        'metadata' => 'Metadata',
        'bodies' => 'Bodies',
        'bodies_pruned' => 'Bodies pruned on :date.',
        'instructions' => 'Instructions',
        'input' => 'Input',
        'context' => 'Context',
        'tools' => 'Tools',
        'output' => 'Output',
        'structured' => 'Structured output',
        'error_message' => 'Error',
        'attempts' => 'Attempts',
    ],

    'attempts' => [
        'attempt' => '#',
        'http_status' => 'HTTP status',
        'tool_calls' => 'Tool calls',
        'error' => 'Error',
    ],

    'widget' => [
        'runs' => 'AI runs (last :days days)',
        'failed' => 'Failed share (last :days days)',
        'cost' => 'AI cost (last :days days)',
        'cache_hit_rate' => 'Cache hit rate (last :days days)',
        'preview_cost' => 'Prompt previews, not included: :cost',
    ],

    /*
     * The refusals saving or previewing a prompt override raises, each on its
     * field. `missing_phrases` names every phrase the body dropped, because
     * the host's parser or its injection fence depends on them. The last four
     * belong to the preview alone.
     */
    'refusals' => [
        'unknown_key' => 'No prompt is registered as [:key].',
        'blank_body' => 'The prompt body cannot be blank.',
        'body_too_long' => 'The prompt body cannot be longer than :max characters.',
        'default_changed' => 'The code default of this prompt changed while you were editing. '
            . 'Reload it and review the new default before saving.',
        'changed_since_loaded' => 'Someone saved or removed this prompt override after you opened it. '
            . 'Copy your text, reload the page and try again.',
        'missing_phrases' => 'The body must keep these phrases: :phrases.',
        'blank_sample' => 'The sample input cannot be blank.',
        'sample_too_long' => 'The sample input cannot be longer than :max characters.',
        'preview_limit' => 'You have reached the limit of :limit previews an hour. Try again in :minutes min.',
        'preview_failed' => 'The preview failed. The error has been reported; try again later.',
    ],

    /*
     * The prompt workbench: staff replace the body of a prompt the host registered in code.
     * `stale` means the code default changed after the edit, `incomplete` that the body lacks
     * a required phrase, `orphaned` that the host no longer registers the key.
     */
    'prompts' => [
        'navigation_label' => 'AI prompts',
        'model_label' => 'AI prompt',
        'plural_model_label' => 'AI prompts',

        'columns' => [
            'key' => 'Key',
            'label' => 'Prompt',
            'status' => 'Status',
            'updated_at' => 'Updated',
        ],

        'statuses' => [
            'current' => 'Current',
            'stale' => 'Stale',
            'incomplete' => 'Incomplete',
            'orphaned' => 'Orphaned',
        ],

        'fields' => [
            'key' => 'Prompt',
            'body' => 'Body',
            'diff' => 'Changes against the code default',
            'reviewed' => 'I reviewed the diff against the new code default',
            'default_body' => 'Code default',
            'boundary' => 'Boundary (always appended, not editable)',
            'sample_input' => 'Sample input',
            'answer' => 'Answer',
            'run' => 'AI run',
            'last_removal' => 'Last override removed',
        ],

        'validation' => [
            'reviewed' => 'Tick the box to confirm you reviewed the diff against the new code default.',
        ],

        'diff' => [
            'from' => 'code default',
            'to' => 'override',
            'identical' => 'The body is the same as the code default.',
            'current' => 'current override',
            'version' => 'this version',
        ],

        'versions' => [
            'title' => 'Versions',
            'created_at' => 'Changed',
            'saved_by' => 'Changed by',
            'unknown_author' => 'Unknown',
            'change' => 'Change',
            // The keys are the values of `AiPromptOverrideChange`.
            'changes' => [
                'saved' => 'Saved',
                'removed' => 'Removed',
            ],
            'removal' => 'By: :user, on: :date',
            'diff_current' => 'What restoring changes in the current body',
            'restore' => [
                'label' => 'Restore this version',
                'heading' => 'Restore this version?',
                'description' => 'Its body is saved as a new version and applies from the next call. Unsaved '
                    . 'changes in the editor are lost.',
                'success' => 'Version restored.',
            ],
        ],

        'actions' => [
            'create' => 'Override a prompt',
            'download' => 'Download body',
            'preview' => [
                'label' => 'Test this body',
                'heading' => 'Test the unsaved body',
                'description' => 'Runs the body in the editor, with the boundary, against your sample input. '
                    . 'The body is not saved as an override and no user sees the answer. When it is on, '
                    . 'the AI run log keeps the prompt, the sample input and the answer.',
                'submit' => 'Run',
            ],
            'promoted' => [
                'label' => 'Promoted to code, delete',
                'heading' => 'Delete this override?',
                'description' => 'Use this once the body lives in the code default. The prompt answers its code '
                    . 'default again from the next call.',
                'success' => 'Override deleted.',
            ],
        ],
    ],

    /*
     * The model settings workbench: staff choose the model, the fallback and the limits of an AI
     * task the host registered in code. `not_applied` means the registration no longer accepts a
     * value, so the code defaults answer; `defaults` that staff returned the task to them. The
     * keys under `refusals`, `statuses` and `changes` are enum values.
     */
    'models' => [
        'navigation_label' => 'AI models',
        'model_label' => 'AI model setting',
        'plural_model_label' => 'AI model settings',

        'fields' => [
            'key' => 'task',
            'model' => 'model',
            'fallback' => 'fallback',
            'max_tokens' => 'max tokens',
            'temperature' => 'temperature',
            'loaded_version' => 'loaded version',
        ],

        'labels' => [
            'key' => 'Task',
            'label' => 'Name',
            'status' => 'Status',
            'model' => 'Model',
            'fallback' => 'Fallback',
            'max_tokens' => 'Max tokens',
            'temperature' => 'Temperature',
            'updated_at' => 'Updated',
            'notice' => 'Note',
            'in_force' => 'Settings in force',
            'code_defaults' => 'Code defaults',
            'hash' => 'Settings hash',
            'version' => 'Version',
            'change' => 'Change',
            'changed_by' => 'Changed by',
            'changed_at' => 'Changed',
        ],

        'hints' => [
            'fallback' => 'Tried when the model fails. Leave empty for none.',
            'max_tokens' => 'From 1 to :max.',
            'temperature' => 'From 0 to :max with at most two decimals. Leave empty for the provider\'s own.',
        ],

        'none' => 'none',
        'summary' => 'Model: :model, fallback: :fallback, max tokens: :max_tokens, temperature: :temperature',

        'statuses' => [
            'current' => 'Applied',
            'defaults' => 'Code defaults',
            'not_applied' => 'Not applied',
            'orphaned' => 'Orphaned',
        ],

        'notices' => [
            'defaults' => 'This task runs on its code defaults. Saving replaces them.',
            'not_applied' => 'These settings are not applied; the code defaults answer. :reasons',
            'orphaned' => 'The application no longer registers this task, so these settings are never applied.',
        ],

        'refusals' => [
            'unknown_key' => 'No AI task is registered as [:key].',
            'model_not_allowed' => 'This task does not allow the chosen model.',
            'fallback_not_allowed' => 'This task does not allow the chosen fallback.',
            'fallback_is_model' => 'The fallback cannot be the same as the model.',
            'max_tokens_out_of_range' => 'The max tokens must be from 1 to :max.',
            'temperature_out_of_range' => 'The temperature must be from 0 to :max with at most two decimals.',
            'temperature_not_accepted' => 'This task takes no temperature.',
            'changed_since_loaded' => 'These settings changed while you were editing. Reload the page and try again.',
        ],

        'changes' => [
            'saved' => 'Saved',
            'restored' => 'Restored version :version',
            'reset' => 'Reset to the code defaults',
        ],

        'actions' => [
            'create' => 'Change a task\'s settings',
            'reset' => [
                'label' => 'Reset to the code defaults',
                'heading' => 'Reset to the code defaults?',
                'description' => 'The task answers its code defaults from the next call. The history stays, and '
                    . 'any version in it can be restored.',
                'success' => 'The task is back on its code defaults.',
            ],
            'restore' => [
                'label' => 'Restore',
                'heading' => 'Restore version :version?',
                'success' => 'Version restored.',
            ],
        ],

        'history' => 'History',
    ],

];
