<?php

namespace GuardLMS\Chamilo {
    // Isolate the HTTP boundary; never open a network connection in these checks.
    function curl_init($url)
    {
        $GLOBALS['fixture_requests'][] = $url;
        return (object) ($GLOBALS['fixture_replies'][parse_url($url, PHP_URL_PATH)] ?? [
            'status' => $GLOBALS['fixture_status'],
            'response' => $GLOBALS['fixture_response'],
        ]);
    }
    function curl_setopt_array($handle, $options)
    {
        $GLOBALS['fixture_options'] = $options;
        return true;
    }
    function curl_exec($handle)
    {
        $body = json_encode($handle->response);
        $GLOBALS['fixture_options'][CURLOPT_WRITEFUNCTION]($handle, $body);
        return true;
    }
    function curl_getinfo($handle, $option)
    {
        return $handle->status;
    }
    function curl_close($handle)
    {
    }
}

namespace {
    require dirname(__DIR__).'/autoload.php';
    function verify($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
        echo 'PASS '.$message."\n";
    }
    $dir = sys_get_temp_dir().'/guardlms-lifecycle-'.bin2hex(random_bytes(8));
    putenv('CHAMILO_GUARDLMS_DATA='.$dir);
    $adapter = new class () extends GuardLMS\Chamilo\Adapter {
        public function site()
        {
            return 'https://lifecycle.example';
        }
        public function inventory($includeConfig)
        {
            return ['siteurl' => $this->site()];
        }
    };
    $c = new GuardLMS\Chamilo\Connector($adapter);
    $c->store->update(static function ($state) {
        return ['token' => 'inventory-fixture', 'last_accepted' => 100, 'sdk_next_attempt' => time() + 86400];
    });
    $GLOBALS['fixture_status'] = 200;
    $GLOBALS['fixture_response'] = ['data' => ['stale' => true]];
    try {
        $c->push(true);
        throw new RuntimeException('Stale snapshot treated as accepted');
    } catch (RuntimeException $error) {
        verify(strpos($error->getMessage(), 'system clock') !== false, 'ignored stale snapshot gives actionable failure');
    }
    $state = $c->store->read();
    verify($state['last_accepted'] === 100 && isset($state['last_error']), 'ignored snapshot preserves the successful reporting time');
    verify(count($GLOBALS['fixture_requests']) === 1, 'ignored snapshot leaves the SDK schedule intact');
    $GLOBALS['fixture_response'] = ['data' => []];
    try {
        $c->push(true);
        throw new RuntimeException('Missing status treated as accepted');
    } catch (RuntimeException $error) {
        verify(strpos($error->getMessage(), 'receipt') !== false && $c->store->read()['last_accepted'] === 100,
            'incomplete receipt preserves the successful reporting time');
    }
    $GLOBALS['fixture_status'] = 401;
    $GLOBALS['fixture_response'] = ['message' => 'Rejected'];
    try {
        $c->push(true);
        throw new RuntimeException('Invalid key accepted');
    } catch (RuntimeException $error) {
        verify($error->getCode() === 401 && $c->store->read()['last_accepted'] === 100, 'credential refusal preserves successful reporting time');
    }
    $c->store->update(static function ($state) {
        $state['sdk_next_attempt'] = 0;
        $state['sdk'] = ['key' => 'previous-browser-key'];
        return $state;
    });
    $GLOBALS['fixture_replies'] = [
        '/api/externalpush/chamilo' => ['status' => 200, 'response' => ['data' => ['stale' => false]]],
        '/api/integrations/sdk-key' => ['status' => 503, 'response' => []],
    ];
    $c->push(true);
    $failed = $c->store->read();
    verify($failed['sdk_refresh_failed'] && $failed['last_accepted'] > 100 && !isset($failed['last_error']), 'SDK failure does not invalidate an accepted inventory');
    verify($failed['sdk']['key'] === 'previous-browser-key' && $failed['sdk_next_attempt'] > time(), 'SDK failure preserves the previous key and schedules a retry');
    $requests = count($GLOBALS['fixture_requests']);
    verify($c->push(true) === ['skipped' => 'not_due'] && count($GLOBALS['fixture_requests']) === $requests, 'SDK refresh waits until its retry is due');

    $c->store->update(static function ($state) {
        $state['sdk_next_attempt'] = time() - 1;
        return $state;
    });
    $GLOBALS['fixture_replies']['/api/integrations/sdk-key'] = ['status' => 200, 'response' => ['data' => ['key' => 'new-browser-key']]];
    $result = $c->push(true);
    $recovered = $c->store->read();
    $newRequests = array_slice($GLOBALS['fixture_requests'], $requests);
    verify($result === ['skipped' => 'not_due'] && count($newRequests) === 1 && parse_url($newRequests[0], PHP_URL_PATH) === '/api/integrations/sdk-key', 'a due SDK refresh runs without resending inventory');
    verify($recovered['sdk']['key'] === 'new-browser-key' && !$recovered['sdk_refresh_failed'], 'SDK recovery installs the new key and clears the warning');
    verify($recovered['last_accepted'] === $failed['last_accepted'] && $recovered['sdk_next_attempt'] > time() + 3600, 'SDK recovery preserves inventory freshness and resumes the normal refresh interval');

    $c->store->update(static function ($state) {
        $state['last_accepted'] = 100;
        $state['sdk_next_attempt'] = 0;
        return $state;
    });
    $GLOBALS['fixture_replies']['/api/externalpush/chamilo']['status'] = 503;
    $GLOBALS['fixture_replies']['/api/integrations/sdk-key']['response']['data']['key'] = 'another-browser-key';
    try {
        $c->push(true);
        throw new RuntimeException('Inventory failure was ignored');
    } catch (RuntimeException $error) {
        $state = $c->store->read();
        verify($error->getCode() === 503 && $state['last_accepted'] === 100 && $state['sdk']['key'] === 'another-browser-key', 'a failed inventory does not stop a due SDK refresh');
    }

    $c->store->update(static function ($state) {
        $state['server_enabled'] = true;
        $state['events'] = [['event' => ['message' => 'old queued event']]];
        $state['sdk'] = ['key' => 'public-fixture', 'enabled' => true, 'subscription_active' => true, 'allowed_domains_match' => true];
        return $state;
    });
    $log = $c->store->path('.php-errors.log');
    file_put_contents($log, "PHP Warning: earlier consent period\n");
    $c->saveOptions(['server_enabled' => false]);
    verify(empty($c->store->read()['events']), 'server opt-out discards queued events');
    file_put_contents($log, "PHP Warning: after opting out\n", FILE_APPEND);
    $c->saveOptions(['server_enabled' => true]);
    GuardLMS\Chamilo\Monitor::importNativeLog($c);
    verify(empty($c->store->read()['events']), 're-enabling capture does not replay diagnostics from the disabled period');
    file_put_contents($log, "PHP Warning: new consented diagnostic\n", FILE_APPEND);
    GuardLMS\Chamilo\Monitor::importNativeLog($c);
    verify(count($c->store->read()['events']) === 1, 'new diagnostics after re-enabling capture are recorded');
    foreach (glob($dir.'/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
