<?php

return [

    /*
    | How many tagged versions of each package are kept (in packages.json and on disk in public/dist and
    | public/meta). Older ones are dropped after each build and by `package-builder:delete-old-package-files`.
    | Dev branches (dev-*) are kept separately, only their latest build. 0 keeps every version.
    */
    'keep_versions' => (int) env('PACKAGE_KEEP_VERSIONS', 3),

    /*
    | A repository webhook builds only the tag that was pushed. Pushes to these branches (comma separated, e.g.
    | "main,master") also build, only that branch; pushes to any other branch are ignored. Empty: tags only.
    */
    'build_branches' => array_values(array_filter(array_map('trim', explode(',', (string) env('PACKAGE_BUILD_BRANCHES', ''))))),

];
