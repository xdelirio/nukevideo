<?php

/**
 * The edge signs what it forwards with credentials that can write to the bucket, so what it agrees
 * to forward is the only thing between a viewer and those writes. The suite has no nginx to send a
 * DELETE through, so this guards the rule itself: at server level, where no location can miss it,
 * and ahead of the locations. The owner's server takes requests from the other edges alone, which
 * forward nothing but what got past this.
 */
it('refuses every method but the reads, before any location', function () {
    $template = file_get_contents(base_path('vod/nginx/edge-server.conf.template'));

    $rule = strpos($template, 'if ($request_method !~ ^(GET|HEAD|OPTIONS)$) {');
    $firstLocation = strpos($template, 'include /usr/local/nginx/conf/healthz.conf;');

    expect($rule)->not->toBeFalse()
        ->and($rule)->toBeLessThan($firstLocation)
        ->and(substr($template, $rule, 80))->toContain('return 405;');
});
