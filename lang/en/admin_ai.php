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
        'started_by' => 'Started by',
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
        'pictures' => 'Pictures',
        'attempts' => 'Attempts',
    ],

    'attempts' => [
        'attempt' => '#',
        'http_status' => 'HTTP status',
        'tool_calls' => 'Tool calls',
        'error' => 'Error',
        'arguments' => 'Arguments',
        'result' => 'Result',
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
            'example' => 'Fill in an example',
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
                    . 'the AI run log keeps the prompt, and the sample input and the answer unless the application '
                    . 'masks them.',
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

    /*
     * The AI tasks: one row and one page for each task the host registered in code.
     */
    'tasks' => [
        'navigation_label' => 'AI tasks',
        'model_label' => 'AI task',
        'plural_model_label' => 'AI tasks',
        'empty' => 'The application registers no AI task.',

        'columns' => [
            'label' => 'Name',
            'state' => 'On or off',
            'model' => 'Model',
            'changed' => 'Changed by staff',
            'next_start' => 'Next start',
            'last_run' => 'Last run',
            'runs' => 'Runs (:days days)',
            'failed' => 'Failed (:days days)',
            'cost' => 'Cost (:days days)',
            'cache' => 'Input from cache (:days days)',
        ],

        'states' => [
            'on' => 'On',
            'off' => 'Off',
            'faulty' => 'Faulty',
        ],

        'fault' => 'Not registered: :parts',
        'unreadable' => 'This task could not be read. The error has been reported.',
        'code_default' => 'Code default',
        'no_runs' => 'No run yet.',

        'parts' => [
            'prompt' => 'Prompt',
            'model' => 'Model',
            'limits' => 'Limits',
            'schedule' => 'Schedule',
        ],

        'fault_parts' => [
            'prompt' => 'prompt [:key]',
            'model' => 'model [:key]',
            'switch' => 'switch [:key]',
            'task' => 'task [:key]',
        ],

        'sources' => [
            'code' => 'Code',
            'override' => 'Override',
        ],

        'sections' => [
            'about' => 'Task',
            'prompt' => 'Prompt',
            'model' => 'Model',
            'switch' => 'Remote switch',
            'limits' => 'Limits',
            'schedule' => 'Schedule',
            'runs' => 'Last runs',
        ],

        'labels' => [
            'description' => 'What it does',
            'key' => 'Key',
            'open_runs' => 'Open runs',
            'covers' => 'Covers',
            'fault' => 'Fault',
            'in_force' => 'In force',
            'source' => 'Source',
            'spent_today' => 'Spent today (UTC)',
            'schedule' => 'Runs by itself',
        ],

        'limits' => [
            'none' => 'No limit',
            'max_steps' => 'Most steps',
            'max_tokens' => 'Most tokens of a run',
            'max_run_cost_usd' => 'Most cost of a run',
            'max_day_cost_usd' => 'Most cost of a day',
            'hint' => 'Up to :cap. Leave empty for the code default.',
            'changed' => 'Changed by staff; the code default is :default.',
            'not_applied' => 'The stored value :value is above what the task allows and is not applied.',
        ],

        'schedule' => [
            'none' => 'Not scheduled',
            'daily_at' => 'Every day at :hour',
            // The intervals are explicit: some locales have one plural form for every count.
            'every_hours' => '{1} Every hour|[2,*] Every :hours hours',
            'mode' => 'Schedule',
            'default' => 'Code default (:schedule)',
            'off' => 'Off',
            'daily' => 'Once a day',
            'hours' => 'Every few hours',
            'hour' => 'At',
            'every' => 'Hours between starts',
            'changed' => 'Changed by staff; the code default is: :default.',
        ],

        'actions' => [
            'open' => 'Open',
            'all_runs' => 'All runs',
            'all_runs_of' => 'All runs of :feature',
            'save' => 'Save',
            'saved' => 'Saved.',
            'run' => [
                'label' => 'Run now',
                'heading' => 'Run this task now?',
                'submit' => 'Run',
                'success' => 'The task was started.',
                'no_limit' => 'No day limit is set for this task.',
                'spent_unknown' => 'Day limit: :limit. What was spent today is not recorded.',
                'left' => 'Day limit: :limit. Spent today: :spent. Left: :left.',
                'open' => 'A run is open right now.',
            ],
            'limits' => [
                'label' => 'Edit limits',
                'description' => 'The application reads these before a call. A saved value applies from the next one.',
            ],
            'schedule' => [
                'label' => 'Edit schedule',
                'description' => 'Times are in :timezone. A saved schedule applies from the next minute.',
            ],
            'reset' => [
                'label' => 'Reset to the code defaults',
                'heading' => 'Reset limits and schedule?',
                'description' => 'The task answers its code limits and runs on its code schedule again.',
                'success' => 'The task is back on its code defaults.',
            ],
        ],

        'refusals' => [
            'unknown_key' => 'No AI task is registered under this key.',
            'faulty' => 'The task names something the application does not register, so it cannot start.',
            'no_run' => 'The application gives this task no way to start it from here.',
            'switched_off' => 'The task is switched off.',
            'too_soon' => 'This task was started by hand a moment ago. Try again in a minute.',
            'changed_since_loaded' => 'This task changed while you were editing. Reload the page and try again.',
            'no_limit' => 'This task has no such limit.',
            'count' => 'Enter a whole number from 1.',
            'cost' => 'Enter an amount in dollars with at most eight decimals.',
            'above_cap' => 'The most this task allows is :cap.',
            'schedule' => 'A task runs at most once an hour: choose off, once a day or every few hours.',
            'not_schedulable' => 'This task takes no schedule.',
        ],
    ],

];
