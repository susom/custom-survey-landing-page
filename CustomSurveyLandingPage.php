<?php
/**
 * Created by PhpStorm.
 * User: andy123
 * Date: 5/16/18
 * Time: 2:00 PM
 */

namespace Stanford\CustomSurveyLandingPage;

use REDCap;

class CustomSurveyLandingPage extends \ExternalModules\AbstractExternalModule
{

    const RATE_LIMIT_WINDOW_SECONDS = 900;
    const RATE_LIMIT_MAX_SESSION_ATTEMPTS = 10;
    const RATE_LIMIT_MAX_IP_ATTEMPTS = 30;
    const SHARED_ADDRESS_FACTOR = 20;
    const RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS = 60;
    const RATE_LIMIT_FILE_TTL_SECONDS = 1800;
    const RATE_LIMIT_PRUNE_INTERVAL_SECONDS = 300;
    const RATE_LIMIT_PRUNE_MAX_FILES = 200;

    public function getAnyImage64($key) {
        $img_doc_id = $this->getProjectSetting($key);
        $path = \Files::copyEdocToTemp($img_doc_id);
        
        if($path) {
            $mime = mime_content_type($path);
            if (!is_string($mime) || !preg_match('/^image\/[a-zA-Z0-9.+-]+$/', $mime)) {
                return false;
            }
            $contents = file_get_contents($path);
            return "data:" . $mime . ";base64," . base64_encode($contents);
        }

        else return false;
    }

    private function ensureSessionStarted(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
    }

    private function getClientIp(): string
    {
        return \System::clientIpAddress() ?: 'unknown';
    }

    /**
     * When REDCap only knows the load balancer's address, all visitors share it. A limit per address then counts everybody
     * together, so it is raised. REDCap knows the visitor's address once the balancer is one of its trusted proxies.
     * The header only tells that there is a proxy; it is never used as an address, because anybody can send one.
     */
    private function getMaxIpAttempts(): int
    {
        $shared = !empty($_SERVER['HTTP_X_FORWARDED_FOR']) && \System::clientIpAddress() === \System::clientIpAddress(false);
        return self::RATE_LIMIT_MAX_IP_ATTEMPTS * ($shared ? self::SHARED_ADDRESS_FACTOR : 1);
    }

    protected function getRateLimitDir(): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'redcap_cslp_rl';
    }

    private function getRateLimitFilePath(int $projectId, string $ip): ?string
    {
        $dir = $this->getRateLimitDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            return null;
        }
        $hash = hash('sha256', $projectId . '|' . $ip);
        return $dir . DIRECTORY_SEPARATOR . $hash . '.json';
    }

    /**
     * Write the complete payload to an already-truncated, rewound stream, handling partial writes.
     * @param resource $fh
     */
    private function writeAll($fh, string $payload): bool
    {
        $length = strlen($payload);
        $writtenTotal = 0;
        while ($writtenTotal < $length) {
            $written = @fwrite($fh, substr($payload, $writtenTotal));
            if ($written === false || $written === 0) {
                return false;
            }
            $writtenTotal += $written;
        }
        return true;
    }

    private function writePruneState($lockFh, int $time, int $skip): bool
    {
        return @ftruncate($lockFh, 0) && @rewind($lockFh) && $this->writeAll($lockFh, "$time $skip") && @fflush($lockFh);
    }

    /**
     * Concurrency-safe opportunistic pruning of expired per-IP rate-limit files.
     * Uses a non-blocking lock file and caps examined entries per sweep to bound latency.
     */
    private function maybePruneRateLimitDir(string $dir, int $now): void
    {
        $lockPath = $dir . DIRECTORY_SEPARATOR . '.prune.lock';
        $lockFh = @fopen($lockPath, 'c+');
        if ($lockFh === false) {
            return;
        }

        try {
            if (!@flock($lockFh, LOCK_EX | LOCK_NB)) {
                return;
            }
            if (!@rewind($lockFh)) {
                return;
            }
            $rawLast = @stream_get_contents($lockFh);
            // "<time of the last sweep> <number of files it got through>"
            $state = is_string($rawLast) && preg_match('/^(\d+)(?: (\d+))?$/', trim($rawLast), $m) ? $m : [];
            $lastRun = (int)($state[1] ?? 0);
            $skip = (int)($state[2] ?? 0);
            if ($lastRun > 0 && ($now - $lastRun) < self::RATE_LIMIT_PRUNE_INTERVAL_SECONDS) {
                return;
            }
            if (!$this->writePruneState($lockFh, $now, $skip)) {
                return;
            }

            $dh = @opendir($dir);
            if ($dh === false) {
                return;
            }
            $examined = $removed = $seen = 0;
            $entry = false;
            try {
                while ($examined < self::RATE_LIMIT_PRUNE_MAX_FILES && ($entry = readdir($dh)) !== false) {
                    if ($entry === '.' || $entry === '..' || !preg_match('/^[0-9a-f]{64}\.json$/', $entry)) {
                        continue;
                    }
                    // Go on where the last sweep stopped, so files behind 200 active ones are reached too.
                    if ($seen++ < $skip) {
                        continue;
                    }
                    $examined++;
                    $filePath = $dir . DIRECTORY_SEPARATOR . $entry;
                    $mtime = @filemtime($filePath);
                    if ($mtime === false || ($now - $mtime) < self::RATE_LIMIT_FILE_TTL_SECONDS) {
                        continue;
                    }
                    $fh = @fopen($filePath, 'c+');
                    if ($fh === false) {
                        continue;
                    }
                    try {
                        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
                            continue;
                        }
                        $stat = @fstat($fh);
                        clearstatcache(true, $filePath);
                        $pathStat = @stat($filePath);
                        if ($stat === false || $pathStat === false || $stat['ino'] !== $pathStat['ino']) {
                            continue;
                        }
                        if (($now - (int)$stat['mtime']) < self::RATE_LIMIT_FILE_TTL_SECONDS) {
                            continue;
                        }
                        if (@unlink($filePath)) {
                            $removed++;
                        }
                    } finally {
                        @flock($fh, LOCK_UN);
                        @fclose($fh);
                    }
                }
            } finally {
                closedir($dh);
            }
            $this->writePruneState($lockFh, $now, $entry === false ? 0 : $skip + $examined - $removed);
        } finally {
            @flock($lockFh, LOCK_UN);
            @fclose($lockFh);
        }
    }

    /**
     * Prune expired timestamps and return [remaining, retry_after].
     * @param int[] $timestamps
     * @return array{0: int[], 1: int}
     */
    private function pruneAttempts(array $timestamps, int $now, int $window): array
    {
        $cutoff = $now - $window;
        $kept = [];
        foreach ($timestamps as $ts) {
            if (is_int($ts) && $ts >= $cutoff) {
                $kept[] = $ts;
            }
        }
        sort($kept);
        $retryAfter = !empty($kept) ? max(1, ($kept[0] + $window) - $now) : 0;
        return [$kept, $retryAfter];
    }

    /**
     * Check per-session and per-IP rate limits without consuming an attempt.
     * Fails closed (unavailable=true) if the per-IP backing store cannot be accessed.
     * @return array{limited: bool, retry_after: int, unavailable: bool}
     */
    public function getRateLimitStatus(int $projectId): array
    {
        $this->ensureSessionStarted();
        $now = time();
        $window = self::RATE_LIMIT_WINDOW_SECONDS;

        $sessionAttempts = $_SESSION['cslp_rate_limit'][$projectId] ?? [];
        if (!is_array($sessionAttempts)) {
            $sessionAttempts = [];
        }
        [$sessionAttempts, $sessionRetry] = $this->pruneAttempts($sessionAttempts, $now, $window);
        if (isset($_SESSION)) {
            $_SESSION['cslp_rate_limit'][$projectId] = $sessionAttempts;
        }
        if (count($sessionAttempts) >= self::RATE_LIMIT_MAX_SESSION_ATTEMPTS) {
            return ['limited' => true, 'retry_after' => $sessionRetry, 'unavailable' => false];
        }

        $ipPath = $this->getRateLimitFilePath($projectId, $this->getClientIp());
        if ($ipPath === null) {
            error_log('CustomSurveyLandingPage: rate limit dir unavailable; failing closed');
            return ['limited' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
        }

        if (is_file($ipPath)) {
            $fh = @fopen($ipPath, 'r');
            if ($fh === false) {
                clearstatcache(true, $ipPath);
                if (!file_exists($ipPath)) {
                    return ['limited' => false, 'retry_after' => 0, 'unavailable' => false];
                }
                error_log('CustomSurveyLandingPage: unable to open rate limit file for reading; failing closed');
                return ['limited' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
            }
            try {
                if (!@flock($fh, LOCK_SH)) {
                    error_log('CustomSurveyLandingPage: unable to lock rate limit file for reading; failing closed');
                    return ['limited' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
                }
                $raw = @stream_get_contents($fh);
                if ($raw === false) {
                    error_log('CustomSurveyLandingPage: unable to read rate limit file; failing closed');
                    return ['limited' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
                }
            } finally {
                @flock($fh, LOCK_UN);
                @fclose($fh);
            }
            $decoded = $raw !== '' ? json_decode($raw, true) : null;
            $ipAttempts = is_array($decoded) ? $decoded : [];
            [$ipAttempts, $ipRetry] = $this->pruneAttempts($ipAttempts, $now, $window);
            if (count($ipAttempts) >= $this->getMaxIpAttempts()) {
                return ['limited' => true, 'retry_after' => $ipRetry, 'unavailable' => false];
            }
        }

        return ['limited' => false, 'retry_after' => 0, 'unavailable' => false];
    }

    /**
     * Atomically check and record an access-code attempt under per-session and per-IP limits.
     * Fails closed (allowed=false, unavailable=true) if the per-IP backing store fails.
     * @return array{allowed: bool, retry_after: int, unavailable: bool}
     */
    public function consumeRateLimitAttempt(int $projectId): array
    {
        $this->ensureSessionStarted();
        $now = time();
        $window = self::RATE_LIMIT_WINDOW_SECONDS;

        $sessionAttempts = $_SESSION['cslp_rate_limit'][$projectId] ?? [];
        if (!is_array($sessionAttempts)) {
            $sessionAttempts = [];
        }
        [$sessionAttempts, $sessionRetry] = $this->pruneAttempts($sessionAttempts, $now, $window);
        if (count($sessionAttempts) >= self::RATE_LIMIT_MAX_SESSION_ATTEMPTS) {
            return ['allowed' => false, 'retry_after' => $sessionRetry, 'unavailable' => false];
        }

        $ipPath = $this->getRateLimitFilePath($projectId, $this->getClientIp());
        if ($ipPath === null) {
            error_log('CustomSurveyLandingPage: rate limit temp dir unavailable; failing closed');
            return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
        }

        $updated = false;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $fh = @fopen($ipPath, 'c+');
            if ($fh === false) {
                error_log('CustomSurveyLandingPage: unable to open rate limit file; failing closed');
                return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
            }

            try {
                if (!@flock($fh, LOCK_EX)) {
                    error_log('CustomSurveyLandingPage: unable to lock rate limit file; failing closed');
                    return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
                }
                // Guard against concurrent opportunistic pruning unlinking this path before LOCK_EX.
                $fhStat = @fstat($fh);
                clearstatcache(true, $ipPath);
                $pathStat = @stat($ipPath);
                if ($fhStat === false || $pathStat === false || $fhStat['ino'] !== $pathStat['ino']) {
                    continue;
                }
                if (!@rewind($fh)) {
                    error_log('CustomSurveyLandingPage: unable to rewind rate limit file; failing closed');
                    return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
                }
                $raw = @stream_get_contents($fh);
                if ($raw === false) {
                    error_log('CustomSurveyLandingPage: unable to read rate limit file; failing closed');
                    return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
                }
                $decoded = $raw !== '' ? json_decode($raw, true) : null;
                $ipAttempts = is_array($decoded) ? $decoded : [];
                [$ipAttempts, $ipRetry] = $this->pruneAttempts($ipAttempts, $now, $window);
                if (count($ipAttempts) >= $this->getMaxIpAttempts()) {
                    return ['allowed' => false, 'retry_after' => $ipRetry, 'unavailable' => false];
                }
                $ipAttempts[] = $now;
                $payload = json_encode($ipAttempts);
                if (!is_string($payload) || !@ftruncate($fh, 0) || !@rewind($fh) || !$this->writeAll($fh, $payload) || !@fflush($fh)) {
                    error_log('CustomSurveyLandingPage: unable to persist rate limit file; failing closed');
                    return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
                }
                $updated = true;
                break;
            } finally {
                @flock($fh, LOCK_UN);
                @fclose($fh);
            }
        }

        if (!$updated) {
            error_log('CustomSurveyLandingPage: rate limit file contention; failing closed');
            return ['allowed' => false, 'retry_after' => self::RATE_LIMIT_UNAVAILABLE_RETRY_SECONDS, 'unavailable' => true];
        }

        $this->maybePruneRateLimitDir($this->getRateLimitDir(), $now);

        $sessionAttempts[] = $now;
        if (isset($_SESSION)) {
            $_SESSION['cslp_rate_limit'][$projectId] = $sessionAttempts;
        }

        return ['allowed' => true, 'retry_after' => 0, 'unavailable' => false];
    }

    /**
     * Validate a survey access code server-side against APP_PATH_SURVEY_FULL so rate limiting
     * is enforced on the module endpoint. Returns 'valid', 'invalid', 'unknown', or 'error'.
     */
    public function verifyAccessCode(string $code): string
    {
        if (!function_exists('curl_init')) {
            return 'error';
        }
        $ch = curl_init(APP_PATH_SURVEY_FULL);
        if ($ch === false) {
            return 'error';
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'id' => 'access_code_form_send',
                'code' => $code,
            ], '', '&'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $status < 200 || $status >= 400) {
            return 'error';
        }
        if (preg_match('/\bid\s*=\s*["\']surveytitlelogo["\']/i', $body)) {
            return 'valid';
        }
        if (preg_match('/\bid\s*=\s*["\']survey_code_form["\']/i', $body)) {
            return 'invalid';
        }
        return 'unknown';
    }

    /**
     * Return Access Code length based on access type
     * 
     * 
    **/
    public function getAccessCodeLength($access) {

        if( $access == 'short' ) {
            return \Survey::SHORT_CODE_LENGTH;
        }
        if( $access == 'numeral' ) {
            return \Survey::ACCESS_CODE_NUMERAL_LENGTH;
        }
        else {
            return \Survey::ACCESS_CODE_LENGTH;
        }
        
    }


    /**
     * Add some context to the config page to help the user-interface
     * @param null $project_id
     * @return bool
     */
    /*
    function redcap_module_configure_button_display($project_id = null) {
        if (!empty($project_id)) {
            $publicUrl = empty($this->getPublicUrl()) ? "''" : json_encode($this->getPublicUrl());
            $shortUrl = empty($this->getShortUrl()) ? "''" : json_encode($this->getShortUrl());
        }

	?>
            <script type="text/javascript">
		var CSLP = CSLP || {};
                CSLP.surveyUrl = <?php echo $publicUrl ?>;
                CSLP.surveyShortUrl = <?php echo $shortUrl ?>;
            </script>
            <style>
                code.selectOnClick { cursor: pointer; }
            </style>
        <?php
        return true;
    }
*/

    public function redcap_module_save_configuration($project_id = null) {
        if (empty($project_id)) return;

        // Check to see if they have asked us to regenerated the short URL
        $this->checkClearShortUrl();
    }


    /**
     * Generate a url to the custom survey entry page
     * @return string
     */
    private function getPublicUrl() {
        global $auth_meth;
        $useApiUrl = $this->getProjectSetting('use-api-url');
        $is_above_843 = REDCap::versionCompare(REDCAP_VERSION, '8.4.3') >= 0;
        $url = ( ($auth_meth === "shibboleth" && $is_above_843 ) || $useApiUrl)  ? $this->getUrl("survey.php", true, true) : $this->getUrl("survey.php");
        return $url;
    }

    private static function startsWith($haystack, $needle)
    {
        $length = strlen($needle);
        return (substr($haystack, 0, $length) === $needle);
    }

    private function getShortUrl() {
        $shortUrl = $this->getProjectSetting('short-url');
        if (empty($shortUrl)) {
            // Try to make one
            $publicUrl = $this->getPublicUrl();
            // $publicUrl = str_replace("localhost","redcap.stanford.edu",$publicUrl);
            $result = getREDCapShortUrl($publicUrl);

            if (isset($result['errorMessage'])) {
                $shortUrl = false;
            } else {
                $shortUrl = $result['url_short'];
                $this->setProjectSetting('short-url', $shortUrl);
            }
        }
        return $shortUrl;
    }


    /** See if we need to reset the short url for this project */
    private function checkClearShortUrl() {
        if ($this->getProjectSetting('clear-short-url')) {
            $this->setProjectSetting('short-url',"");
            $this->getShortUrl();
            $this->setProjectSetting('clear-short-url',0);
        }
    }


    function redcap_every_page_top($project_id = null) {

        if (PAGE === "DataEntry/index.php") {
            ?>
                <script>
                    // Wait for the url to appear on the Survey Access Code page
                    waitForUrl = function(selector, callback) {
                        if (jQuery(selector).text().length) {
                            callback();
                        } else {
                            setTimeout(function() {
                                waitForUrl(selector, callback);
                            }, 100);
                        }
                    };

                    // Override the getAccessCode with an anonymous function
                    (function () {
                        waitForUrl('textarea.staticInput', function() {

                            // work the magic
                            var shortUrl = <?php echo json_encode($this->getShortUrl()) ?>;
                            var publicUrl = <?php echo json_encode($this->getPublicUrl()) ?>;

                            function getUrlDiv(url, id, name) {
                                $d = '<div id="' + id + '" style="font-size:12px;padding:10px 0 10px;">' +
                                        '<div style="font-weight:bold;font-size:12px;line-height:1.8;margin-left:5px;">' + name + '</div>' +
                                        '<input id="' + id + '" value="' + url + '" onclick="this.select();" readonly="readonly" class="staticInput" style="width:90%;max-width:600px;margin-bottom:5px;margin-right:5px;">' +
                                    '</div>';
                                return $($d);
                            }

                            var ta = $('textarea.staticInput');
                            ta.after(getUrlDiv(shortUrl, 'custShortUrl', 'Custom Short URL'));
                            ta.after('<div style="padding:0px 0px 4px 10px;color:#444;font-size:12px;line-height:1.8;">OR:</div>');
                            ta.after(getUrlDiv(publicUrl,'custPubUrl', 'Custom Long URL'));
                            ta.after('<div style="padding:15px 0px 0px 10px;color:#444;font-size:12px;line-height:1.8;">OR, use your Custom Survey Landing Page EM URLs:</div>');
                        });
                    })();
                </script>
            <?php
        }

        if (PAGE === "Surveys/invite_participants.php") {
            ?>
                <script>

                    // HTML Elements
                    var separator = '<fieldset style="margin:25px 0 0;padding:10px 10px 6px;border:0;border-top:1px solid #ccc;font-weight:normal;"><legend style="padding:0 3px;margin-left:10px;color:#666;font-size:15px;">OR</legend></fieldset>';
                    var alert = '<div class="mt-3 alert alert-info" style="font-size:13px;border-color: #bee5eb !important;font-weight:normal;"><i class="fas fa-info-circle"></i> This URL has been generated by Custom Survey Landing Page EM.</div>';

                    // URL Insertion for Participant List Tab

                    // Wait for the url to appear on the Survey Access Code page
                    waitForUrl = function(selector, callback) {
                        if (jQuery(selector).length) {
                            callback();
                        } else {
                            setTimeout(function() {
                                waitForUrl(selector, callback);
                            }, 100);
                        }
                    };

                    // Override the getAccessCode with an anonymous function
                    (function () {
                        waitForUrl('textarea.staticInput', function() {

                            // work the magic
                            var shortUrl = <?php echo json_encode($this->getShortUrl()) ?>;
                            var publicUrl = <?php echo json_encode($this->getPublicUrl()) ?>;

                            // Get insert point:
                            var ta = $('textarea.staticInput');

                            function getUrlDiv(url, id, name) {
                                $d = '<div style="font-size:12px;line-height:1.8;margin-left:5px;margin-top:15px;">' + name + '</div>' +
                                     '<textarea id="' + id + '" class="staticInput" style="margin-left:22px;white-space:normal;color:#111;font-size:16px;width:420px;" readonly="readonly" onclick="this.select();">' + 
                                     ''+ url +'' +
                                     '</textarea>' + 
                                     '</div>';
                                return $($d);
                            }

                            // Append elements

                            // Append short URL only if has been generated                            
                            ta.after(alert);

                            if(shortUrl != false) {
                                ta.after(getUrlDiv(shortUrl, 'custShortUrl', 'Custom Short URL'));
                            }

                            ta.after(getUrlDiv(publicUrl,'custPubUrl', 'Custom Long URL'));
                            ta.after('<div style="margin:10px 0 8px;">1.)  Go to Custom Survey Landing Page:</div>')
                            ta.after(separator);

                        });
                    })();

                    // URL Insertion for Public Survey Tab

                    // Wait for the url to appear on the Survey Access Code page
                    waitForElement = function(selector, callback) {
                        if (jQuery(selector).length) {
                            callback();
                        } else {
                            setTimeout(function() {
                                waitForElement(selector, callback);
                            }, 100);
                        }
                    };

                    // Override the getAccessCode with an anonymous function
                    (function () {

                        // Add some custom JS to update the Access Code page with the alternate URLs
                        waitForElement('#longurl', function() {
                            // work the magic
                            var shortUrl = <?php echo json_encode($this->getShortUrl()) ?>;
                            var publicUrl = <?php echo json_encode($this->getPublicUrl()) ?>;

                            // Get insert point:
                            var ta = $('#shorturl_div');

                            function getUrlDiv(url, id, name) {

                                $d= '<!-- ' + name +' -->' +
                                    '<div style="padding:5px 0px 6px;">' +
                                    '<div style="float:left;font-weight:bold;font-size:12px;line-height:1.8;">' + name +':</div>' +
                                    '<input id="' + id + '" value="' + url +'" onclick="this.select();" readonly="readonly" class="staticInput" style="float:left;width:80%;max-width:400px;margin-bottom:5px;margin-right:5px;">' +
                                    '<button class="btn btn-defaultrc btn-xs btn-clipboard" title="Copy to clipboard" data-clipboard-target="#' + id + '" style="padding:3px 8px 3px 6px;"><i class="fas fa-paste"></i></button>' +
                                    '</div>' +
                                    '<div class="clear"></div>' + 
                                    alert;


                                return $($d);
                            }

                            //  Append elements

                            ta.before(separator);
                            ta.before(getUrlDiv(publicUrl,'custPubUrl', 'Custom Long URL '));

                            // Append short URL only if has been generated
                            if(shortUrl != false) {
                                ta.before(separator);
                                ta.before(getUrlDiv(shortUrl, 'custShortUrl', 'Custom Short URL'));
                            }

                        });
                    })();

                </script>
            <?php
        }
    }

}
