<?php

/**
 * The /demo pages: working examples, each with its code under it. Nothing else uses
 * them - press "Remove what they made" on /demo, then delete this directory.
 */
return [
    'status'            => true,
    'name'              => 'examples',
    'description'       => 'Working examples with their code. Delete modules/Examples when not wanted.',
    'author'            => 'zFramework',
    'created_at'        => '2027-01-01 00:00:00',
    'framework_version' => '3.6.1',
    'module_version'    => '1.0.0',
    'sort'              => -1,
    'callback'          => function () {
        $GLOBALS['menu']['examples'] = [
            'icon'  => 'fad fa-flask',
            'title' => _l('lang.examples'),
            'route' => route('examples')
        ];
    }
];
