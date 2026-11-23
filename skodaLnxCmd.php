#!/usr/bin/env php
<?php

/**
 *  PHP Skoda Public API implementations.
 *
 *  https://github.com/mem76/skodaLnxCmd
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  As a special exception to the GNU General Public License version 3,
 *  the copyright holders of this library give you permission to link
 *  this library with independent modules to produce an executable,
 *  regardless of the license terms of these independent modules, and to
 *  copy and distribute the resulting executable under terms of your choice,
 *  provided that you also meet, for each linked independent module, the
 *  terms and conditions of the license of that module. An independent
 *  module is a module which is not derived from or based on this library.
 *  If you modify this library, you may extend this exception to your
 *  version of the library, but you are not obligated to do so. If you do
 *  not wish to do so, delete this exception statement from your version.
 *
 * Škoda API documentation
 * https://public.api.connect.skoda-auto.cz/docs/swagger-ui/index.html#/
 */

class skodaApi 
{
    private const string API_HOST = 'https://public.api.connect.skoda-auto.cz/api/v1';
    private const string APP_ID = 'com.github.com.mem76.skodaLnxCmd';
    private static ?string $vin = null;
    private static ?string $key = null;
    private static ?string $pin = null;
    private static ?string $cacheDir = null;
    /** @var int Default temp for AC and aux heater */
    private static int $heatTemp = 20;
    /** @var int Default run time for aux heater */
    private static int $auxHeaterRunTimeMinutes = 30;
    private static array $_CACHE = array();
    private static ?string $errorMsg = null;
    private static array $errorLog = array();

    protected const int MSG_LEVEL_INFO = 1;
    protected const int MSG_LEVEL_WARNING = 2;
    protected const int MSG_LEVEL_ERROR = 3;

    /**
     * Return min max time of the 'getCarCapturedTimestamp'
     *
     * This value shows when the data in question was from the
     * car to Škoda.
     * @return array
     */
    public static function getCarCapturedTimestamps () : array
    {
        $status = self::getStatus();
        $return = array();
        $dates = array();
        array_walk_recursive($status, function ($value, $key) use (&$dates) {
            if ($key === 'carCapturedTimestamp') {
                try {
                    $dates[] = (new DateTimeImmutable($value))->getTimestamp();
                } catch (DateMalformedStringException $e) {
                    echo "Invalid date string: {$e->getMessage()}\n";
                    exit();
                }
            }
        });
        if (count($dates) === 0) {
            return array();
        }
        $return['min'] = date('Y-m-d\TH:iP', min($dates));
        $return['max'] = date('Y-m-d\TH:iP', max($dates));
        return $return;
    }
    /**
     * Get estimated charge compete.
     * @return string|null Date/time in ISO format.
     */
    public static function getChargeDone(): ?string
    {
        if (!self::isCharging()) {
            return null;
        }
        if (self::getChargeRate() !== null && self::getChargeRate() <= 0) {
            // Negative charge rate, occurs if AC uses more power than the charger brings in.
            return null;
        }
        $status = self::getStatus();
        $doneAt = $status['vehicle']['charging']['status']['fullyChargedAt'] ?? null;
        if (is_null($doneAt)) {
            return null;
        }
        return @date('c', strtotime($doneAt)) ?: null;
    }

    /**
     * Return remaining charge time.
     * @param bool $minutes Return number of minuts as int if true, else retun text.
     * @return string|int|null
     */
    protected static function getChargeDoneIn(bool $minutes=false): null|string|int
    {
        if (!self::isCharging()) {
            return null;
        }
        if (self::getChargeRate() !== null && self::getChargeRate() <= 0) {
            // Negative charge rate, occurs if AC uses more power than the charger brings in.
            return null;
        }
        if (!self::isCharging()) {
            return null;
        }
        if (self::getChargeRate() !== null && self::getChargeRate() > 0) {
            // Negative charge rate, occurs if AC uses more power than the charger brings in.
            return null;
        }
        // "remainingTimeToFullyChargedInMinutes" is a bad metric, the car set the value, and the API send this value
        // minutes, sometime more than an hour after it is fetched. This results in a bad experience do to bad numbers.
        // By calculating it from "fullyChargedAt" the error will be less than if the number from the API is used.
        $endTime=strtotime(self::getChargeDone());
        if($endTime){
            $timeLeft = $endTime - time();
            $doneIn = max(0, $timeLeft / 60);
        } else {
            $status = self::getStatus();
            $doneIn = $status['vehicle']['charging']['status']['remainingTimeToFullyChargedInMinutes'] ?? null;
        }
        if (is_null($doneIn)) {
            return null;
        }
        if ($minutes) {
            return (int)$doneIn;
        }
        if ($doneIn < 60) {
            return (int)$doneIn . ' minutes';
        }
        $h = (int)($doneIn / 60);
        $m = $doneIn % 60;
        if ($h < 24) {
            $ret=$h==1?"$h hour and ":"$h hours";
            if ($m != 0) $ret .= $m == 1 ? " and $m minute" : " and $m minutes";
            return $ret;
        }
        $d = (int)($h / 24);
        $h = $h % 24;
        return "$d days and $h hours";
    }

    public static function getAcStatusValue():?string
    {
        $status = self::getStatus();
        if (empty($status['vehicle']['airConditioning']['state'])) {
            return null;
        }
        return $status['vehicle']['airConditioning']['state'];
        
    }

    /**
     * Return error message.
     * 
     * Functions store a human-readable message on error, is message can be retried by this function.
     * @return string|null
     */
    public static function getErrorMsg(): ?string
    {
        return self::$errorMsg;
    }
    protected static function setErrorMsg(string $msg):void
    {
        self::serverStatus($msg, self::MSG_LEVEL_ERROR);
        self::$errorMsg = $msg;
        self::$errorLog[] = $msg;
    }
    public static function getErrorLog(): array
    {
        return self::$errorLog;
    }

    /**
     * Set VIN number
     *
     * Set VIN via alternative method
     * @param string $vin
     * @return void
     */
    public static function setVinNumber(string $vin):void
    {
        self::$vin = $vin;
    }

    /**
     * Set API key
     *
     * Set API key via alternative method
     * @param string $key
     * @return void
     */
    public static function setApiKey(string $key):void
    {
        self::$key = $key;
    }

    /**
     * Some functions need a security pin.
     * @param int|string $pin
     * @return void
     */
    public static function setSecurityPin(int|string $pin):void
    {
        self::$pin = $pin;
    }
    
    public static function getAcStatus():?bool
    {
        $state = self::getAcStatusValue();
        if ($state == 'OFF') {
            return false;
        }
        if (preg_match('/^(UNSUPPORTED|UNKNOWN)$/', $state)) {
            return null;
        }
        if (preg_match('/^(COOLING|HEATING|HEATING_AUXILIARY|VENTILATION|COMPLETED)$/', $state)) {
            return true;
        }
        return null;
    }
    protected static function getAcTargetTemp() :?int {
        $status = self::getStatus();
        if(empty($status['vehicle']['airConditioning']['targetTemperature']['value'])) {
           return null; 
        }
        if (is_numeric($status['vehicle']['airConditioning']['targetTemperature']['value'])) {
            return (int)$status['vehicle']['airConditioning']['targetTemperature']['value'];
        }
        return null;
    }

    protected static function getChargingState(): ?string
    {
        $status = self::getStatus();
        if (empty($status['vehicle']['charging']['status']['state'])) {
            return null;
        }
        return $status['vehicle']['charging']['status']['state'];
    }

    public static function isCharging(): ?bool
    {
        $status = self::getStatus();
        $charge = $status['vehicle']['charging']['status']['state'];
        if (preg_match('/^(CONSERVING|CHARGING)$/', $charge)) {
            return true;
        }
        if (preg_match('/^(CONNECT_CABLE|DISCHARGING|READY_FOR_CHARGING|CHARGING_INTERRUPTED)$/', $charge)) {
            return false;
        }
        return null;
    }
    public static function isCableConnected(): bool
    {
        if (self::isCharging()) {
            // If charging => the cable must be connected.
            return true;
        }
        $status = self::getStatus();
        if (!empty($status['vehicle']['charging']['status']['plugConnectionState'])) {
            if ($status['vehicle']['charging']['status']['plugConnectionState'] == 'CONNECTED') {
                return true;
            }
        }
        $charge = $status['vehicle']['charging']['status']['state'];
        if (preg_match('/^(CONNECT_CABLE)$/', $charge)) {
            return false;
        }
        if (preg_match('/^(READY_FOR_CHARGING)$/', $charge)) {
            return true;
        }
        return false;
        
    }

    public static function isLightsOn(): ?bool
    {
        $status = self::getStatus();
        // /vehicle/status/overall/lights
        if (empty($status['vehicle']['status']['overall']['lights'])) {
            return null;
        }
        if ($status['vehicle']['status']['overall']['lights'] == 'ON') {
            return true;
        } elseif ($status['vehicle']['status']['overall']['lights'] == 'OFF') {
            return false;
        }
        return null;
    }

    /**
     * Use charge-profile name and parking address to detect if car "is home"
     *  * SKODA_ISHOME_CHARGE_PROFILE
     *  * SKODA_ISHOME_PARKING_ADDRESS
     * @return bool|null true = is_home, null = env-var not set
     */
    public static function isHome(): ?bool
    {
        $filter_charge_profile = self::getE('SKODA_ISHOME_CHARGE_PROFILE');
        $filter_parking_addr = self::getE('SKODA_ISHOME_PARKING_ADDRESS');
        if (empty($filter_charge_profile) && empty($filter_parking_addr)) {
            return null;
        }
        $chargeProfile = self::getChargingProfileName();
        if (is_string($chargeProfile) && is_string($filter_charge_profile)
                && strtolower($chargeProfile) == strtolower($filter_charge_profile)) {
            return true;
        }
        $parking_addr = self::getParkingLocation();
        if (is_string($parking_addr) && is_string($filter_parking_addr) 
                && strlen($filter_parking_addr) > 3
                && str_contains(strtolower($parking_addr), strtolower($filter_parking_addr))) {
            return true;
        }
        return false;
    }

    private static function getStatus()
    {
        self::init();
        $cacheID = __FUNCTION__;
        if (isset(self::$_CACHE[$cacheID])) {
            return self::$_CACHE[$cacheID];
        }
        if (file_exists('dev.skoda.status.json')) {
            // Load local json file (for testing).
            $jsonString = file_get_contents('dev.skoda.status.json');
            if (json_validate($jsonString)) {
                echo "DEV: Loading local test file" . PHP_EOL;
                self::$_CACHE[$cacheID] = json_decode($jsonString, true);
                return self::$_CACHE[$cacheID];
            }
        }
        $d = self::getCachedStatus();
        if (is_array($d)) {
            self::$_CACHE[$cacheID] = $d;
            return $d;
        }
        $uri = 'https://public.api.connect.skoda-auto.cz/api/v1/vehicles/' . self::$vin;
        $rez = self::_apiFetch($uri);
        $data = json_decode($rez['http_body'], true);
        self::$_CACHE[$cacheID] = $data;
        self::saveCachedStatus($data);
        return self::$_CACHE[$cacheID];
    }
    
    public static function getMsg() : ?array {
        return self::getCachedStatus('msg');
    }

    /**
     * Return cached JSON file as Array if exists. 
     * @param string $id
     * @return array|null
     */
    private static function getCachedStatus(string $id = 'status'): ?array
    {
        $cacheFile = self::getCacheFileName($id);
        if ($id == 'status') {
            $ttl = self::getCacheTtl();
        } elseif ($id == 'msg') {
            $ttl = max(550, self::getCacheTtl());
        } else {
            $ttl = 3600;
        }
        if (
                file_exists($cacheFile) &&
                (time() - filemtime($cacheFile)) < $ttl
        ) {
            return json_decode(file_get_contents($cacheFile), true);
        }
        return null;
    }

    public static function getCacheFileName(string $id = 'status'): ?string
    {
        if (!preg_match('/^(status|rate|support|msg)$/', $id)) {
            return null;
        }
        return sprintf(
                '/run/user/%d/' . self::APP_ID . '/' . $id . '.cache.json',
                posix_getuid()
        );
    }

    /**
     * Disk cache TTL
     * 
     * This function keeps status cache just shy of 5 min, but:
     * * increase cache time if the API has been heavily used.
     * * reduce cache time if rate-limit period is soon over
     * @return int
     */
    protected static function getCacheTtl(): int
    {
        $ttl = 290; // 4:50 min
        if (is_numeric(self::getE('SKODA_STATUS_TTL'))) {
            $ttl = max(30, (int)self::getE('SKODA_STATUS_TTL'));
            $ttl = min($ttl, 1800);
        }
        $rate = self::getRateLimitStatus();
        if ($rate == array()) { //First run since reboot?
            return max(300, $ttl);
        }
        $age = time() - $rate['timestamp'];
        $rate_reset = max(0, $rate['ratelimit-reset'] - $age);
        if ($age > $rate['ratelimit-reset']) { // New period started => low TTL
            return 60;
        }
        if ($rate['ratelimit-remaining'] < 2) { 
            // 0 or 1 req left
            return max($rate_reset + 10, $ttl, 300);
        }
        if ($rate['ratelimit-remaining'] <= 6) {
            // Keep 6 req/hour for commands (20 - 1req/5min = 6)
            $sec_per_request = max(1, (int)($rate_reset / $rate['ratelimit-remaining']));
            return max(60, $sec_per_request * 2);
        }
        $sec_per_request = max(1, (int)($rate_reset / ($rate['ratelimit-remaining']) - 4));
        if ($sec_per_request < 20) {
            // Let's refresh before new period starts
            return 30;
        }
        return max($ttl, $sec_per_request);
    }

    /**
     * Returns env-var $id if exist or config file as fallback.
     * @param $id
     * @return string|null
     */
    private static function getE($id): ?string
    {
        if (getenv($id)) {
            return getenv($id);
        }
        $return=self::getConfigValue(self::getConfigFileName(), $id);
        if ($return) {
            return $return;
        }
        if (file_exists('/.env')) {
            // Running inside a Docker container?
            return self::getConfigValue('/.env', $id);
        } 
        // HomeAssistant (options from HA that is mounted into the container)
        if (file_exists('/data/options.json') && json_validate(file_get_contents('/data/options.json'))) {
            $jsonString = file_get_contents('/data/options.json');
            $jsonArray = json_decode($jsonString, true);
            if (isset($jsonArray[$id])) {
                return $jsonArray[$id];
            }
        }
        return null;
    }

    private static function getConfigValue(string $filename, string $key): ?string
    {
        if (!is_readable($filename)) {
            return null;
        }
        $content = file_get_contents($filename);
        $pattern = "/^" . preg_quote($key, '/') . "='([^']*)'$/m";
        if (preg_match($pattern, $content, $matches)) {
            return $matches[1];
        }
        return null;
    }

    public static function getConfigFileName(): string
    {
        return getenv('HOME') . '/.config/' . self::APP_ID . '/config.conf';
    }

    public static function getRateLimitStatus(): array
    {
        if (key_exists('rate_limit', self::$_CACHE)) {
            return self::$_CACHE['rate_limit'];
        }
        $cache = self::getCachedStatus('rate');
        if (is_array($cache)) {
            return $cache;
        }
        return array();
    }

    /**
     * Return rendered image URI of the vehicle 
     * @return string|null
     */
    public static function getRenderUrl(): ?string
    {
        $status = self::getStatus();
        if (!empty($status['vehicle']['renderUrl']))
        {
            return $status['vehicle']['renderUrl'];
        }
        return null;
    }

    /**
     * @param string $uri
     * @param array $data
     * @param array $options Options array('http_method'=>'POST','timeout' => 10)
     * @return array
     *
     * keys: 'http_code', 'http_headers' , 'result'
     */
    protected static function _apiFetch(string $uri, array $data = array(), array $options = array()): array
    {
        if (!self::$key) {
            self::setErrorMsg(__FUNCTION__ . ': api_key_missing');
            return array();
        }
        $http_method = 'GET';
        if (@$options['http_method'] == 'POST' || @$options['http_method'] == 'GET' || @$options['http_method'] == 'PUT') 
            $http_method = $options['http_method'];
        $curlArray = array();
        $headers[] = "X-API-Key: " . self::$key;
        $curlArray[CURLOPT_URL] = $uri;
        $curlArray[CURLOPT_HEADER] = true;
        if (@is_numeric($options['timeout'])) {
            $curlArray[CURLOPT_TIMEOUT] = (int)$options['timeout'];
        } else {
            $curlArray[CURLOPT_TIMEOUT] = 10;
        }
        if ($http_method == 'POST') {
            $curlArray[CURLOPT_POST] = true;
            if (!empty($data)) {
                $headers[] = "Content-Type: application/json";
                $curlArray[CURLOPT_POSTFIELDS] = json_encode($data);
            }
        }
        elseif ($http_method == 'PUT') {
            // Škoda API is badly implemented, use CURLOPT_CUSTOMREQUEST = PUT instead of CURLOPT_PUT = true.
            $curlArray[CURLOPT_CUSTOMREQUEST] = $http_method;
            if (!empty($data)) {
                $headers[] = "Content-Type: application/json";
                $curlArray[CURLOPT_POSTFIELDS] = json_encode($data);
            }
        }
        
        $curlArray[CURLOPT_HTTPHEADER] = $headers;
        $curlReturn = self::curl($curlArray);
        $return = $curlReturn;
        $return['http_header'] = substr($curlReturn['response'], 0, $curlReturn['header_size']);
        $return['http_body'] = substr($curlReturn['response'], $curlReturn['header_size']);
        unset($return['header_size']);
        unset($return['response']);
        self::analyzeHeader($return['http_header']);
        return $return;
    }

    private static function init(): void
    {
        if (self::$key) {
            return;
        }
        self::$key = self::getE('SKODA_KEY');
        if (!self::$pin) self::$pin = self::getE('SKODA_PIN');
        if (!self::$vin) self::$vin = self::getE('SKODA_VIN');
        if (!self::$key || !self::$vin) {
            echo "ERROR: Key and/or vin not set." . PHP_EOL . PHP_EOL;
            return;
        }
        if(is_numeric(self::getE('SKODA_TARGET_TEMP'))) self::$heatTemp = (int)self::getE('SKODA_TARGET_TEMP');
        if(is_numeric(self::getE('SKODA_AUX_HEATER_RUNTIME'))) 
            self::$auxHeaterRunTimeMinutes = (int)self::getE('SKODA_AUX_HEATER_RUNTIME');
        
        // Override timezone
        $overrideTimeZone = self::getE('SKODA_TIMEZONE');
        if (in_array($overrideTimeZone, DateTimeZone::listIdentifiers(), true)) {
            date_default_timezone_set($overrideTimeZone);
        }
    }

    private static function curl(array $curlArray): array
    {
        $return = array();
        $curlHandle = curl_init();
        if (!key_exists(CURLOPT_URL, $curlArray)) {
            return $return;
        }
        $curlArray[CURLOPT_RETURNTRANSFER] = true;
        curl_setopt_array($curlHandle, $curlArray);
        $return['response'] = curl_exec($curlHandle);
        $curl_info = curl_getinfo($curlHandle);
        if (key_exists('http_code', $curl_info)) $return['http_code'] = $curl_info['http_code'];
        if (key_exists('content_type', $curl_info)) $return['content_type'] = $curl_info['content_type'];
        if (curl_errno($curlHandle)) {
            $return['curl_errno'] = curl_errno($curlHandle);
            $return['curl_error'] = curl_error($curlHandle);
        }
        if (@$curlArray[CURLOPT_HEADER]) {
            $return['header_size'] = curl_getinfo($curlHandle, CURLINFO_HEADER_SIZE);
        }
        return $return;
    }

    /**
     * Extract data from HTTP header, stored in self::$_CACHE['rate_limit'].
     * @param string $header
     * @return void
     */
    private static function analyzeHeader(string $header): void
    {
        $headers = array();
        $lines = explode("\r\n", $header);
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            list($key, $value) = explode(':', $line, 2);
            $headers[trim($key)] = trim($value);
        }
        $o = array();
        foreach (array('ratelimit-limit', 'ratelimit-remaining', 'ratelimit-reset', 'x-api-key-expires-at') as $key) {
            $o[$key] = $headers[$key];
        }
        $o['timestamp'] = time();
        self::saveCachedStatus($o, 'rate');
        self::$_CACHE['rate_limit'] = $o;
    }

    private static function saveCachedStatus(array $data, string $id = 'status'): bool
    {
        $cacheFile = self::getCacheFileName($id);
        if (!file_exists(dirname($cacheFile))) {
            mkdir(dirname($cacheFile), 0777, true);
        }
        $ret = file_put_contents($cacheFile, json_encode($data, JSON_PRETTY_PRINT));
        if ($ret === false) {
            return false;
        }
        return true;
    }
    
    protected static function saveMsg(array $data): bool
    {
        return self::saveCachedStatus($data, 'msg');
    }

    public static function serverStatus(string $string, int $level = self::MSG_LEVEL_INFO, ?int $http_code = null):void
    {
        if (!strlen($string)) {
            return;
        }
        if ($level == self::MSG_LEVEL_INFO) $lev = 'info';
        elseif ($level == self::MSG_LEVEL_WARNING) $lev = 'warning';
        elseif ($level == self::MSG_LEVEL_ERROR) $lev = 'error';
        else return;
        $msg = array();
        $msg['status_message'] = $string;
        $msg['status_level'] = $lev;
        $msg['status_timestamp'] = date(DATE_ATOM, time());
        $msg['status_http_code'] = $http_code;
        self::saveMsg($msg);
    }

    protected static function vehicleSupport(string $method = '', bool $silent = false): ?bool
    {
        if ($method == '') {
            return null;
        }
        $support = self::getVehicleSupport();
        if (!empty($support)) {
            if (in_array($method, $support['functions'], true)) {
                return true;
            } else {
                return false;
            }
        }
        self::setErrorMsg('Not able to fetch support list.');
        return null;
    }
    public static function vehicleSupportChargeModes(string $mode = ''): ?bool
    {
        if ($mode == '') {
            return null;
        }
        $status = self::getStatus();
        // /vehicle/charging/settings/availableChargeModes
        if (empty($status['vehicle']['charging']['settings']['availableChargeModes'])) {
            return null;
        }
        $modes = $status['vehicle']['charging']['settings']['availableChargeModes'];
        if (in_array($mode, $modes)) {
            return true;
        }
        self::setErrorMsg('Vehicle does not support this charging mode.');
        return false;
    }

    /**
     * Return list of the car's supported functions
     * @param bool $noCache If true: Do not used cached date, and refresh cache.
     * @return array
     */
    public static function getVehicleSupport(bool $noCache = false): array
    {
        self::init();
        $fileName = self::getCacheFileName('support');
        if (rand(0, 100) == 0) {
            // 1% chance for a cache refresh.
            $noCache = true;
        }
        if (!$noCache && $fileName && file_exists($fileName)) {
            return json_decode(file_get_contents($fileName), true);
        }
        $status = self::getStatus();
        $return = array();
        if (empty($status['vehicle']['operations'])) {
            self::setErrorMsg(__FUNCTION__ . ': Vehicle support list not valid.');
            return array();
        }
        foreach ($status['vehicle']['operations'] as $operation) {
            $return['functions'][] = $operation['name'];
        }
        ;
        foreach ($status['vehicle']['charging']['settings']['availableChargeModes'] as $mode) {
            $return['chargeModes'][] = $mode;
        }
        self::saveCachedStatus($return, 'support');
        return $return;
    }

    /**
     * @return float|null charging power in kW
     */
    public static function getChargingPower(): ?float
    {
        if (!self::isCharging()) {
            return null;
        }
        $status = self::getStatus();
        $chargePower = $status['vehicle']['charging']['status']['chargePowerInKw'] ?? null;
        if (is_numeric($chargePower)) {
            return (float)$chargePower;
        }
        return null;
    }

    /**
     * @return int|null charge rate in km/h
     */
    public static function getChargeRate(): ?int
    {
        if (!self::isCharging()) {
            return null;
        }
        $status = self::getStatus();
        $chargeRate = $status['vehicle']['charging']['status']['chargingRateInKilometersPerHour'] ?? null;
        if (is_numeric($chargeRate)) {
            return (int)$chargeRate;
        }
        return null;
    }

    /**
     * @return int|null Target SoC in %
     */
    public static function getChargeTargetSoc(): ?int {
        $status = self::getStatus();
        if (!empty($status['vehicle']['chargingProfiles']['currentVehiclePositionProfile']['id'])){
            $profile=self::getChargingProfileData();
            if (!empty($profile['settings']['targetStateOfChargeInPercent']) && is_numeric($profile['settings']['targetStateOfChargeInPercent'])){
                return (int)$profile['settings']['targetStateOfChargeInPercent'];
            }
        }
        $socTarget = $status['vehicle']['charging']['settings']['targetStateOfChargeInPercent'] ?? null;
        if (is_numeric($socTarget)) {
            return (int)$socTarget;
        }
        return null;
    }

    /**
     * @return string|null Charge type. Valid values as Nov 2026: "AC", "DC" or null.
     */
    public static function getChargeType(): ?string
    {
        if (!self::isCharging()) {
            return null;
        }
        $status = self::getStatus();
        // vehicle.charging.status.chargeType
        $chargeType = $status['vehicle']['charging']['status']['chargeType'] ?? null;
        if (is_string($chargeType)) {
            return $chargeType;
        }
        return null;
    }

    /**
     * Return Charge Current setting
     * 
     * This setting is shown as "Current limiting" in the APP as per Sep. 2026.
     * 
     * @return string Returns the "Current limiting" setting
     * Valid return strings as Sep. 2026
     * * REDUCED Charge at reduced AC current (limits 8A in europe and 10A in the US.)..
     * * MAXIMUM Charge max as instructet by the EVSE.
     * 
     * * Newer implementaion uses getMaxChargeCurrentAcAmpere
     */
    public static function getMaxChargeCurrentAc() :string
    {
        $status = self::getStatus();
        // First test if we have an active charge profile, as maxChargingCurrent in profile does not show in
        // '/vehicle/charging/settings/'.
        if (!empty($status['vehicle']['chargingProfiles']['currentVehiclePositionProfile']['id'])){
            $profile=self::getChargingProfileData();
            if (!empty($profile['settings']['maxChargingCurrent']) && is_string($profile['settings']['maxChargingCurrent'])){
                return $profile['settings']['maxChargingCurrent'];
            }
        }
        if (empty($status['vehicle']['charging']['settings']['maxChargeCurrentAc'])) {
            return '';
        }
        if (!is_string($status['vehicle']['charging']['settings']['maxChargeCurrentAc'])){
            return '';
        }
        return $status['vehicle']['charging']['settings']['maxChargeCurrentAc'];
    }

    /**
     * Returns the charge setting for "max charging current" in amps.
     * 
     * @return int|null Amps 5 to 32
     * 
     * Return null if the car does not support this setting.
     */
    public static function getMaxChargeCurrentAcAmpere() :?int
    {
        $status = self::getStatus();
        if (empty($status['vehicle']['charging']['settings']['maxChargeCurrentAcAmpere'])) {
            return null;
        }
        if (!is_numeric($status['vehicle']['charging']['settings']['maxChargeCurrentAc'])){
            return null;
        }
        return (int)$status['vehicle']['charging']['settings']['maxChargeCurrentAc'];
    }

    public static function getLockedStatus(): ?string
    {
        $status = self::getStatus();
        if (empty($status['vehicle']['status']['overall']['doorsLocked'])) {
            return null;
        }
        return $status['vehicle']['status']['overall']['doorsLocked'];
    }

    public static function getOdo(): ?int
    {
        $status = self::getStatus();
        if (empty($status['vehicle']['odometer']['mileageInKm'])) {
            return null;
        }
        if (!@is_numeric($status['vehicle']['odometer']['mileageInKm'])) {
            return null;
        }
        $return = (int)$status['vehicle']['odometer']['mileageInKm'];
        if ($return <= 0) {
            return null;
        }
        return $return;
    }

    public static function getParkingCoordinates(): array
    {
        if (self::getE('SKODA_DISABLE_GPS')) {
            // User as opted for disabling GPS related functions
            return array();
        }
        $status = self::getStatus();
        if(!empty($status['vehicle']['parkingPosition'])) {
            if (key_exists('gpsCoordinates', $status['vehicle']['parkingPosition'])) {
                return $status['vehicle']['parkingPosition']['gpsCoordinates'];
            }
        }
        return array(
                'latitude' => null,
                'longitude' => null 
        );
    }

    public static function getParkingLocation(): ?string
    {
        if (self::getE('SKODA_DISABLE_GPS')) {
            // User as opted for disabling GPS related functions
            return null;
        }
        $status = self::getStatus();
        if(empty($status['vehicle']['parkingPosition'])) {
            return null;
        }
        $parking = $status['vehicle']['parkingPosition'];
        if ($parking['state'] == 'PARKED') {
            return $parking['formattedAddress'];
        }
        return null;
    }

    /**
     * Return current charging profile
     * @return array|null
     */
    protected static function getChargingProfile(): ?array
    {
        // TODO: Use vehicleSupport to prevent API fetch for ICE 
        $status = self::getStatus();
        // vehicle.chargingProfiles.currentVehiclePositionProfile
        if (empty($status['vehicle']['chargingProfiles']['currentVehiclePositionProfile'])) {
            return null;
        }
        return $status['vehicle']['chargingProfiles']['currentVehiclePositionProfile'];
    }

    /**
     * Returns current charging profile name
     * @return string|null
     */
    public static function getChargingProfileName(): ?string
    {
        $prof = self::getChargingProfile();
        if (empty($prof)) {
            return null;
        }
        if (key_exists('name', $prof)) {
            return trim($prof['name']);
        }
        return null;
    }

    /**
     * Returns current charging profile id
     * @return int|null
     */
    public static function getChargingProfileId(): ?int
    {
        $prof = self::getChargingProfile();
        if (empty($prof)) {
            return null;
        }
        if (key_exists('id', $prof) && is_numeric($prof['id'])) {
            return (int)$prof['id'];
        }
        return null;
    }

    /**
     * Remaining range in km () (ICE/Hybrid and EVs)
     * @return int|null
     */
    public static function getRange(): ?int
    {
        $status = self::getStatus();
        // Detect ICE/hybrid
        
        if (@is_numeric(($status['vehicle']['charging']['status']['battery']['remainingCruisingRangeInMeters']))) {
            return (int)($status['vehicle']['charging']['status']['battery']['remainingCruisingRangeInMeters'] / 1000);
        }
        return null;
    }

    public static function getSoc(): ?int
    {
        $status = self::getStatus();
        if (@is_numeric(($status['vehicle']['charging']['status']['battery']['stateOfChargeInPercent']))) {
            return (int)$status['vehicle']['charging']['status']['battery']['stateOfChargeInPercent'];
        }
        return null;
    }

    /**
     * Purge disk cache.
     * Purging disk cache after changes (like turning on AC) can improve user experience
     * 
     * @param bool $force Purge cache regardless of API throtling status.
     * @return void
     */
    private static function purgeCache(bool $force = false): void
    {
        if (self::getE('SKODA_NO_CLEAR_CACHE')) {
            return;
        }
        if (!$force) {
            $ttlLimit = 2 * max(290, (int)self::getE('SKODA_STATUS_TTL'));
            if (self::getCacheTtl() > $ttlLimit) {
                return;
            }
            $rate = self::getRateLimitStatus();
            if ($rate['ratelimit-remaining'] < 3) {
                return;
            }
        }
        $fileName = self::getCacheFileName('status');
        if (file_exists($fileName)) @unlink($fileName);
    }

    protected static function getPlateNumber(): ?string
    {
        $status = self::getStatus();
        return $status['vehicle']['licensePlate'] ?? null;
    }

    /**
     * Returns the user set vehicle name
     * @return string|null
     */
    protected static function getVehicleName(): ?string
    {
        $status = self::getStatus();
        return $status['vehicle']['name'] ?? null;
    }


    /**
     * Returns data array to send to the API.
     * @param int $temp
     * @return array
     */
    public static function mkAcBody(int $temp): array
    {
        // limit range from 16°C to 29°C
        $temp = max(16, $temp);
        $temp = min(29, $temp);
        $a = array();
        $a['targetTemperature']['value'] = $temp;
        $a['targetTemperature']['unit'] = 'CELSIUS';
        $a['airConditioningWithoutExternalPower'] = true;
        return $a;
    }

    /**
     * @param int $temp Temp in °C (16 - 29 °C)
     * @param int $timeLimit Run time in minutes (10 to 60 min.)
     * @return array
     */
    public static function mkHeatBody(int $temp, int $timeLimit): array
    {
        /* Sample
         * {
         * "targetTemperature": {
         * "value": 22,
         * "unit": "CELSIUS"
         * },
         * "spin": "1234",
         * "durationInSeconds": 120,
         * "startMode": "HEATING"
         * }
         * */
        $temp = max(16, $temp);
        $temp = min(29, $temp);
        $timeLimit = max(10, $timeLimit);
        $timeLimit = min(60, $timeLimit);
        $a = array();
        $a['targetTemperature']['value'] = $temp;
        $a['targetTemperature']['unit'] = 'CELSIUS';
        $a['spin'] = self::$pin;
        $a['durationInSeconds'] = $timeLimit * 60;
        $a["startMode"] = "HEATING";
        return $a;
    }

    /**
     * Turn on auxiliary heater.
     *
     * Run time note:
     * * Monthly maintenance run: It is recommended to run the heater for 10-20 min at least once a month.
     * * Recommended minimum run: The heater should not be run for less than 10 min.
     * * Maximum run: The heater should not be run longer than the estimated drive time (12V battery needs to charge)
     * @param int|null $temp Temp in celcius Default: null = self::$heatTemp
     * @param int|null $runTime Run time in minutes min: 10 min, default: 30 min.
     * @return bool|null
     */
    public static function startAuxiliaryHeating(?int $temp = null, ?int $runTime = null): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            return null;
        }
        if ($temp === null) $temp = self::$heatTemp;
        if ($runTime === null) $runTime = self::$auxHeaterRunTimeMinutes;
        $temp = max(10, $temp);
        $temp = min(30, $temp);
        $runTime = max(10, $runTime);
        $runTime = min(60, $runTime);
        $data = self::mkHeatBody($temp, $runTime);
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/auxiliary-heating/start';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, $data, $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
    }
    public static function startCharging(): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            return null;
        }
        if (self::isCharging()) {
            // Is charging return OK.
            return true;
        }
        if (self::getChargingState()!='READY_FOR_CHARGING') {
            self::setErrorMsg( 'Car not plugged inn? Trying in case of stale data.');
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging/start';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, array(), $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
    }
    public static function stopCharging(): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            return null;
        }
        if (!self::isCharging()) {
            return true;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging/stop';
        $option = array('http_method' => 'POST');
        $ret=self::_apiFetch($uri, array(), $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
        
    }

    /**
     * Set charge limit to active charging profile or general setting.
     * @param int $soc Target SoC valid values: 50, 60, 70, 80, 90, 100
     * @return bool|null
     */
    public static function setChargingLimit(int $soc = 80): ?bool
    {
        /*
         * Note: 
         * * This function returns HTTP 500 error if it is run again before the last has been sent to the car.
         * * The MySkoda phone app changes the active profile, while the API does not change the current profile. To
         *   fix this this function will change the current profile.
         */
        $soc = (int)round($soc,-1);
        $soc = max(50, $soc);
        $soc = min(100, $soc);
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        if (!self::filterChargingProfile()) {
            echo "Skipping command set charging limit, wrong charging profile\n";
            return true;
        }
        $id = self::getChargingProfileId();
        if ($id) {
            $profileData = self::getChargingProfileData();
            if (!empty($profileData['settings']['targetStateOfChargeInPercent'])) {
                $profileData['settings']['targetStateOfChargeInPercent'] = $soc;
                $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging-profiles/' . $id;
                $opts = array('http_method' => 'PUT');
                $result = self::_apiFetch($uri, $profileData, $opts);
                if ($result['http_code'] < 300) {
                    return true;
                }
                self::errorHandling($result);
                return false;
            }
        }
        $data['targetStateOfChargeInPercent'] = $soc;
        $opts = array('http_method' => 'PUT');
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging/limit';
        $result = self::_apiFetch($uri, $data, $opts);
        if ($result['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($result);
        return false;
    }

    /**
     * Set max charge current to 8A (only supported via charging profiles)
     *
     * @return null|bool
     */
    public static function setChargeCurrentSlow(): ?bool
    {
        if (!self::vehicleSupport('updateChargingProfile')) {
            self::serverStatus('updateChargingProfile not supported by car', self::MSG_LEVEL_WARNING);
            echo "Not supported by car";
            return null;
        }
        $id = self::getChargingProfileId();
        if ($id == null) {
            echo "There is no active charging profile";
            self::serverStatus('No active charging profile - unable to change current limit.', self::MSG_LEVEL_WARNING);
            return null;
        }
        // From API doc: The vehicle applies the submitted profile as a whole, so send the complete profile.
        $data = self::getChargingProfileData();
        // settings/maxChargingCurrent
        if (empty($data['settings']['maxChargingCurrent'])) {
            // Data sanity check failed.
            return null;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging-profiles/' . $id;
        $data['settings']['maxChargingCurrent'] = 'REDUCED';
        $opts = array('http_method' => 'PUT');
        $result = self::_apiFetch($uri, $data, $opts);
        if ($result['http_code'] < 300) {
            return true;
        }
        return false;
    }

    /**
     * Set charge current to max (only supported via charging profiles)
     * @return bool|null
     */
    public static function setChargeCurrentMax()
    {
        if (!self::vehicleSupport('updateChargingProfile')) {
            echo "Not supported by car";
            self::serverStatus('updateChargingProfile not supported by car', self::MSG_LEVEL_WARNING);
            return null;
        }
        $id = self::getChargingProfileId();
        if ($id == null) {
            self::serverStatus('No active charging profile - unable to change current limit.', self::MSG_LEVEL_WARNING);
            echo "There is no active charging profile";
            return null;
        }
        // From API doc: The vehicle applies the submitted profile as a whole, so send the complete profile.
        $data = self::getChargingProfileData();
        // settings/maxChargingCurrent
        if (empty($data['settings']['maxChargingCurrent'])) {
            // Data sanity check failed.
            return null;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging-profiles/' . $id;
        $data['settings']['maxChargingCurrent'] = 'MAXIMUM';
        $opts = array('http_method' => 'PUT');
        $result = self::_apiFetch($uri, $data, $opts);
        if ($result['http_code'] < 300) {
            return true;
        }
        return false;
    }

    /**
     * Fetch current charing profile data.
     * @return array|null
     */
    protected static function getChargingProfileData(): ?array
    {
        $status = self::getStatus();
        if (empty($status['vehicle']['chargingProfiles']['profiles'])) {
            return null;
        }
        $profiles = $status['vehicle']['chargingProfiles']['profiles'];
        if (!is_array($profiles)) {
            return null;
        }
        $return = null;
        $id = self::getChargingProfileId();
        if ($id == null) {
            return null;
        }
        foreach ($profiles as $profile) {
            if ($profile['id'] == $id) {
                $return = $profile;
            }
        }
        return $return;
    }

    /**
     * @param string $mode
     * @return bool|null
     * 
     * 
     * Valid modes per september 2026
     * 
     * * `HOME_STORAGE_CHARGING`
     * * `IMMEDIATE_DISCHARGING`
     * * `MANUAL`
     * * `ONLY_OWN_CURRENT`
     * * `PREFERRED_CHARGING_TIMES`
     * * `TIMER`
     * * `TIMER_CHARGING_WITH_CLIMATISATION`
     */
    public static function setChargeMode(string $mode = 'MANUAL'): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            return null;
        }
        $valid = array();
        // TODO: Fetch supported mode from API
        if (!in_array($mode, $valid)) {
            return null;
        }
        $option = array('http_method' => 'PUT');
        $data["chargeMode"] = $mode;
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/charging/mode';
        $ret = self::_apiFetch($uri, $data, $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
    }


    public static function isPinSet(): bool
    {
        if (self::$pin) {
            return true;
        }
        if (self::getE('SKODA_PIN')) {
            self::$pin = self::getE('SKODA_PIN');
            return true;
        }
        return false;
    }

    public static function startActiveVentilation(): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        if (empty(self::$vin) || empty(self::$key)) {
            self::setErrorMsg('Cars VIN and/or API-KEY not set.');
            return null;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/active-ventilation/start';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, array(), $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
    }
    protected static function errorHandling (array $array): void
    {
        if (!key_exists("http_code", $array)) {
            return;
        }
        if ($array["http_code"] > 399) {
            $msg='';
            if (key_exists("http_body", $array)) {
                if (json_validate($array["http_body"])) {
                    $tmp = json_decode($array["http_body"], true);
                    if (key_exists('title',$tmp)) {
                        $msg = $tmp['title'];
                    }
                    if (!empty($tmp['detail'])) {
                        if (strlen($msg)) {
                            $msg = $msg . " - ";
                        }
                        $msg = $tmp['detail'];
                    }
                } else {
                    $msg = 'Unknown response';
                }
            }
            self::setErrorMsg('HTTP-'.$array["http_code"] . ": " . $msg);
            print_r($array);
        }
    }

    /**
     * Apply filter from SKODA_CHARGE_PROFILE_FILTER
     * @return bool Returns true if this charge-profile can be changed.
     */
    protected static function filterChargingProfile(): bool
    {
        $filter = self::getE('SKODA_CHARGE_PROFILE_FILTER');
        if (empty($filter)) {
            return true;
        }
        if (is_numeric($filter) && $filter == self::getChargingState()) {
            return true;
        }
        if (is_string($filter) && $filter == self::getChargingProfileName()) {
            return true;
        }
        return false;
    }

    public static function startAirConditioning(?int $temp = null): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        if ($temp === null) $temp = self::$heatTemp;
        $temp = max(10, $temp);
        $temp = min(30, $temp);
        $data = self::mkAcBody($temp);
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/air-conditioning/start';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, $data, $option);
        if ($ret==array()) {
            self::setErrorMsg('Unknow error, no data from _apiFetch() in line ' . __LINE__);
            return false;
        }
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
    }

    public static function stopActiveVentilation(): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        if (empty(self::$vin) || empty(self::$key)) {
            self::setErrorMsg('Cars VIN and/or API-KEY not set.');
            return null;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/active-ventilation/stop';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, array(), $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            return true;
        }
        self::errorHandling($ret);
        return false;
    }

    public static function stopAirConditioning(): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        if (empty(self::$vin) || empty(self::$key)) {
            self::setErrorMsg('Cars VIN and/or API-KEY not set.');
            return null;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/air-conditioning/stop';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, array(), $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            if ($ret['http_code'] == 202 ) {
                self::serverStatus('AC stop command sent.');
            } 
            return true;
        }
        self::errorHandling($ret);
        return false;
    }

    public static function stopAuxiliaryHeating(): ?bool
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        if (!self::$pin) {
            return null;
        }
        $uri = self::API_HOST . '/vehicles/' . self::$vin . '/auxiliary-heating/stop';
        $option = array('http_method' => 'POST');
        $ret = self::_apiFetch($uri, array(), $option);
        if ($ret['http_code'] < 300) {
            self::purgeCache();
            //HTTP 202 = heater turned off
            return true;
        }
        self::errorHandling($ret);
        return false;
    }

    public static function updateChargingProfile()
    {
        if (!self::vehicleSupport(__FUNCTION__)) {
            self::serverStatus(__FUNCTION__ . ' not supported by vehicle.', self::MSG_LEVEL_WARNING);
            return null;
        }
        //TODO: Add code
        return null;

    }
}

class skodaLnxCmd extends skodaApi {
    public static function help(): void
    {
        $cmd='skodaLnxCmd.php';
        $col=strlen($cmd) + 10;
        echo "HELP " . PHP_EOL . PHP_EOL;
        echo "Options:" . PHP_EOL;
        echo mb_str_pad("$cmd AC:", $col)      . "Turn on AC (heat/cool) [EVs and PHEVs]." . PHP_EOL;
        echo mb_str_pad("$cmd heat:", $col)    . "Turn on heat (Webasto/Eberspächer) [ICE vehicles]." . PHP_EOL;
        echo mb_str_pad("$cmd vent:", $col)    . "Turn on fan for cooling [ICE vehicles]" . PHP_EOL;
        echo mb_str_pad("$cmd reset:", $col)   . "Reset AC and heat" . PHP_EOL;
        echo mb_str_pad("$cmd status:", $col)  . "Display status." . PHP_EOL;
        echo mb_str_pad("$cmd support:", $col) . "What do you car support." . PHP_EOL;
        echo PHP_EOL . PHP_EOL;
        echo "Config:"
                . "The script needs the VIN and API key. The pin will be requested if not found." . PHP_EOL
                . "Set the following as env vars or in the configure file:" . PHP_EOL
                . "You can get the VIN and API key from the mySkoda app." . PHP_EOL
                . "# Filename: " . self::getConfigFileName() . PHP_EOL;
        echo "SKODA_VIN='TMBJB9NY5RF999999'" . PHP_EOL;
        echo "SKODA_KEY='msk_lkjadsfpoiaupojljm'" . PHP_EOL;
        echo "SKODA_PIN='1234'" . PHP_EOL;
        echo PHP_EOL . PHP_EOL;
        echo "# Note: This program have no affiliations with Škoda, it is published 'as is'. The script is" . PHP_EOL;
        echo "# primary made for the author to start the AC (cooling and heating) from Linux command line." . PHP_EOL;
        echo "# The application is tested against a 2025/11 Škoda Elroq." . PHP_EOL;
        echo PHP_EOL . PHP_EOL;
        echo "©2026 MEM76: https://github.com/mem76/skodaLnxCmd" . PHP_EOL;
        exit();
    }

    /**
     * @return string[]
     */
    public static function timeSinceCarDataFetch(): array
    {
        $time = self::getCarCapturedTimestamps();
        foreach (array('max', 'min') as $key) {
            if (key_exists($key, $time)) {
                $unixTimestamp = strtotime($time[$key]);
                $time[$key] = self::convertSecondsToTime(time() - $unixTimestamp);
            }
        }
        return $time;
    }

    /**
     * Returns string 1:04 hours or 2 days
     * @param int $seconds Number of seconds (positive numbers)
     * @return string
     */
    protected static function convertSecondsToTime(int $seconds): string
    {
        $hours = floor($seconds / 3600);
        $minutes = floor($seconds / 60 % 60);
        $seconds = $seconds % 60;
        if ($hours > 23) {
            return floor($hours / 24) . " days";
        }
        if ($hours) {
            return sprintf("%02d:%02d hours", $hours, $minutes);
        } elseif ($minutes > 4) {
            return sprintf("%02d minutes", $minutes);
        } else {
            return sprintf("%02d:%02d minutes", $minutes, $seconds);
        }
    }

    public static function isCLI(): bool
    {
        return (PHP_SAPI === 'cli');
    }

    /**
     * @return string One of 'Windows', 'BSD', 'Darwin', 'Solaris', 'Linux' or 'Unknown'
     */
    public static function OS(): string
    {
        return PHP_OS_FAMILY;
    }

    public static function printJsonStatus(): void
    {
        $a = array();
        $a['capabilities'] = self::getCapabilityArray();
        if (empty($a['capabilities']['charging'])) {
            $a['charging'] = null;
            $a['charge_cable_connected'] = null;
            $a['charge_current_limited'] = null;
            $a['charge_current_limit_amps'] = null;
            $a['charge_done'] = null;
            $a['charge_power'] = null;
            $a['charge_rate'] = null;
            $a['charge_target_soc'] = null;
            $a['charge_type'] = null;
            $a['charging_profile_name'] = null;
            $a['charging_profile_id'] = null;
        } else {
            $a['charging'] = self::isCharging();
            $a['charge_cable_connected'] = self::isCableConnected();
            if (self::getMaxChargeCurrentAc() == 'MAXIMUM') {
                $a['charge_current_limited'] = false;
            } elseif (self::getMaxChargeCurrentAc() == 'REDUCED') {
                $a['charge_current_limited'] = true;
            } else {
                $a['charge_current_limited'] = null;
            }
            // as of 2026, no Škoda models have this implemented.
            $a['charge_current_limit_amps'] = self::getMaxChargeCurrentAcAmpere();
            $a['charge_done'] = self::getChargeDone();
            $a['charge_power'] = self::getChargingPower();
            $a['charge_rate'] = self::getChargeRate();
            $a['charge_target_soc'] = self::getChargeTargetSoc();
            $a['charge_type'] = self::getChargeType();
            $a['charging_profile_name'] = self::getChargingProfileName();
            $a['charging_profile_id'] = self::getChargingProfileId();
        }
        if (empty($a['capabilities']['ac'])) {
            $a['ac'] = null;
            $a['ac_state'] = null;
            $a['ac_target_temp'] = null;
        } else {
            $a['ac'] = self::getAcStatus();
            $a['ac_state'] = self::getAcStatusValue();
            $a['ac_target_temp'] = self::getAcTargetTemp();
        }
        if (empty($a['capabilities']['heat'])) {
            $a['aux_heat_status'] = null;
            $a['aux_heat'] = null;
        } else {
            $a['aux_heat_status'] = false;
            $a['aux_heat'] = false;
        }
        if (empty($a['capabilities']['vent'])) {
            $a['ventilation_status'] = null;
            $a['ventilation'] = null;
        } else {
            $a['ventilation_status'] = false;
            $a['ventilation'] = false;
        }
        $a['lights'] = self::isLightsOn();
        $a['locked_status'] = self::getLockedStatus();
        $a['locked'] = $a['locked_status'] === 'YES';
        $a['odometer'] = self::getOdo();
        $a['parking_location'] = self::getParkingLocation();
        $a['parking_coordinates']= self::getParkingCoordinates();
        $a['is_home'] = self::isHome();
        $a['range'] = self::getRange();
        $a['soc'] = self::getSoc(); //Note: Hybrids have SOC even if they can not be charged.
        $a['meta'] = self::createMetaArray();
        echo json_encode($a, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    }
    protected static function createMetaArray(): array
    {
        $a = array();
        $meta=self::getRateLimitStatus();
        $a['rate_limit_reset'] = @is_numeric($meta['ratelimit-reset']) ? (int)$meta['ratelimit-reset'] : null;
        $a['rate_limit_remaining'] = @is_numeric($meta['ratelimit-remaining']) ? (int)$meta['ratelimit-remaining'] : null;
        $a['rate_limit'] = @is_numeric($meta['ratelimit-limit']) ? (int)$meta['ratelimit-limit'] : null;
        $a['key_expires_date'] = !empty($meta['x-api-key-expires-at']) ? $meta['x-api-key-expires-at'] : null;
        $a['cache_timestamp'] = key_exists('timestamp', $meta) ? $meta['timestamp'] : null;
        $a['cache_ttl'] = self::getCacheTtl();
        $a['cache_age'] = !empty($a['cache_timestamp']) ? time() - $a['cache_timestamp'] : null;
        $update = self::getCarCapturedTimestamps();
        $a['fetched_from_api'] = !empty($a['cache_timestamp']) ? date(DATE_ATOM, $a['cache_timestamp']) : null;
        $a["vehicle_report_timestamp_min"] = $update['min'];
        $a["vehicle_report_timestamp_max"] = $update['max'];
        $a['vehicle_name'] = self::getVehicleName();
        $a['vehicle_plate_number'] = self::getPlateNumber();
        $a['vehicle_image_uri'] = self::getRenderUrl();
        return $a;
    }
    public static function printStatus(): void
    {
        $width = 70;
        $plateNumber = self::getPlateNumber();
        $top = mb_str_pad("[" , ($width - strlen($plateNumber)) / 2, "#", STR_PAD_LEFT);
        echo mb_str_pad($top . $plateNumber . ']', $width, "#");
        echo PHP_EOL;
        $print=array();
        $print[0][0] = mb_str_pad("ODO:", 8) . self::getOdo() . ' km';
        $print[1][0] = mb_str_pad("SOC:", 8) . self::getSoc() . '%';
        $print[2][0] = mb_str_pad("Range: ", 8) . self::getRange() . ' km';
        $print[3][0] = mb_str_pad("Locked: ", 8) . self::getLockedStatus();

        if (self::isCharging()) {
            $print[0][1] = "Is charging";
            if( skodaApi::getMaxChargeCurrentAcAmpere() > 32) {
                $print[0][1] .= ' (Reduced charge current: ' . skodaApi::getMaxChargeCurrentAcAmpere() . 'A)';
            } elseif (skodaApi::getMaxChargeCurrentAc() == 'REDUCED') {
                $print[0][1] .= " (Reduced charge current)";
            }
            $print[1][1] = mb_str_pad("Charging power:", 16) . self::getChargingPower() . ' kW';
            $print[2][1] = mb_str_pad("Charging rate:", 16) . self::getChargeRate() . ' km/h';
            if (self::getChargingState()=='CONSERVING') {
                $print[3][1] = "Done charging";
            } else {
                //$print[3][1] = "Done at: " . self::getChargeDone();
                $print[3][1] = "Done in: " . self::getChargeDoneIn();
            }
        } else {
            $print[0][1] = "Not charging";
            if (self::getChargingState()=='READY_FOR_CHARGING') {
                $print[1][1] = "Connected, not charging";
            } else {
                $print[1][1] = "";
            }
            $print[2][1] = "";
            $print[3][1] = "";
        }
        $col0 = 23;
        $col1 = $width - $col0;
        foreach ($print as $row) {
            echo mb_str_pad('# ' . $row[0], $col0 - 1);
            echo mb_str_pad('# ' . $row[1], $col1 - 1);
            echo " #";
            echo PHP_EOL;
        }
        echo mb_str_pad('#', $width, '#') . PHP_EOL;
        if (self::getParkingLocation()) {
            $str = "# Parked: " . self::getParkingLocation();
            echo mb_str_pad($str, $width - 1) . '#' . PHP_EOL;
            if (self::isLightsOn()) {
                $str = "# Lights on. ";
                echo mb_str_pad($str, $width - 1) . '#' . PHP_EOL;
            }
        }
        if (self::getAcStatus()) {
            $str = "# AC: On, target: " . self::getAcTargetTemp() . '°C';
            $str .= ' (' . self::getAcStatusValue() . ')';
            echo mb_str_pad($str, $width-1) . '#'. PHP_EOL;
        }
        if (self::getParkingLocation() || self::getAcStatus()){
            echo mb_str_pad('#', $width, '#') . PHP_EOL;
        }

        $rateArray = self::getRateLimitStatus();
        $updateTimes=self::timeSinceCarDataFetch();
        if (count($rateArray)) {
            $rate = 'Rate limit: '
                    . $rateArray['ratelimit-remaining'] . '/' . $rateArray['ratelimit-limit']
                    . ' (' . floor(
                            ($rateArray['ratelimit-reset'] - (time() - $rateArray['timestamp']))
                            / 60) . ' minutes left)';
            echo mb_str_pad('# ' . $rate, $width - 1) . '#' . PHP_EOL;
        }
        if (count($updateTimes)) {
            if ($updateTimes['min'] == $updateTimes['max']) {
                echo mb_str_pad('# Reported by car: ' . $updateTimes['min'] . ' ago', $width - 1) . '#' . PHP_EOL;
            } else {
                echo mb_str_pad('# Reported by car: ' . $updateTimes['min'] . ' - ' . $updateTimes['max'] . ' ago', $width - 1) . '#' . PHP_EOL;
            }
        }
        if (!empty($rateArray['x-api-key-expires-at'])) {
            echo mb_str_pad('# ' . "Key expires: " . $rateArray['x-api-key-expires-at'], $width - 1) . '#' . PHP_EOL;
        }
        echo mb_str_pad('#', $width, '#') . PHP_EOL;
        // Update support list while we have fetched the data. 
        skodaApi::getVehicleSupport(true);
    }
    public static function reset():void
    {
        $vent = self::stopActiveVentilation();
        $ac = self::stopAirConditioning();
        $heat = self::stopAuxiliaryHeating();
        if ($ac !== false && $heat !== false && $vent !== false) {
            $msg = 'HVAC off command sent.';
            self::serverStatus($msg);
            return;
        }
    }

    public static function requestSecurityPin(): void
    {
        if (self::isPinSet()){
            return;
        }
        echo "Enter security PIN: ";
        $pin = trim(fgets(STDIN));
        self::setSecurityPin($pin);
    }

    private static function getCapabilityArray() :array
    {
        return  [
                'ac' => self::vehicleSupport('startAirConditioning', true)
                        && self::vehicleSupport('stopAirConditioning', true),
                'charging' => self::vehicleSupport('startCharging', true)
                        && self::vehicleSupport('stopCharging', true),
                'heat' => self::vehicleSupport('startAuxiliaryHeating', true)
                        && self::vehicleSupport('stopAuxiliaryHeating', true),
                'vent' => self::vehicleSupport('startActiveVentilation', true)
                        && self::vehicleSupport('stopActiveVentilation', true),
        ];
    }
}


/* 
 * The class license ends at the class boundaries. The rest of the code below is simple boilerplate code, and therefor
 * licensed under MIT.
 */

// Check if curl is installed
if (!extension_loaded('curl')) {
    fwrite(STDERR, "Error: PHP cURL extension is not installed or enabled.\n");
    exit(1);
}

// Check argument
if ($argc < 2) {
    echo "Usage: {$argv[0]} <action>\n";
    echo "Valid actions: AC, heat, status, json, reset, help\n";
    exit(1);
}

$action = strtolower($argv[1]);
if (@$argv[2]) {
    $arg = $argv[2];
} else {
    $arg = null;
}
// Help
if ($action == 'help') {
    skodaLnxCmd::help();
}

// Request PIN for all actions except status
if (preg_match('/^(heat(|-on))$/', $action)) {
    skodaLnxCmd::requestSecurityPin();
    // Exit if PIN is empty
    if (!skodaLnxCmd::isPinSet()) {
        echo "Security PIN is required.\n";
        exit(1);
    }
}

switch ($action) {
    case 'ac':
    case 'ac-on':
        if (skodaLnxCmd::startAirConditioning()) {
            $msg="AC start command sent.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        } else {
            echo "An error occurred" . PHP_EOL;
            echo skodaLnxCmd::getErrorMsg() . PHP_EOL;
        }
        break;
    case 'current-low':
    case 'current-min':
        if (skodaLnxCmd::setChargeCurrentSlow()) {
            $msg = "Limit charge current command sent.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        }
        break;
    case 'current-max':
        if (skodaLnxCmd::setChargeCurrentMax()) {
            $msg = "Max charge current command sent.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        }
        break;
    case 'heat':
    case 'heat-on':
        $ret = skodaLnxCmd::startAuxiliaryHeating();
        if ($ret === null) {
            echo "Function not supported by vehicle.\n";
        }
        break;
    case 'heat-off':
        $ret = skodaLnxCmd::stopAuxiliaryHeating();
        if ($ret) {
            $msg = "Heating start command sent.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        }
        break;
    case 'vent':
    case 'vent-on':
        $ret = skodaLnxCmd::startActiveVentilation();
        if ($ret) {
            $msg = "Ventilation start command sent.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        } elseif ($ret === null) {
            echo "Function not supported by vehicle.\n";
        }
        break;
    case 'vent-off':
        $ret = skodaLnxCmd::stopActiveVentilation();
        if ($ret === null) {
            echo "Function not supported by vehicle.\n";
        }
        break;
    case 'status':
        skodaLnxCmd::printStatus();
        break;
    case 'json':
        skodaLnxCmd::printJsonStatus();
        break;
    case 'reset':
        skodaLnxCmd::reset();
        break;
    case 'ac-off':
    case 'ac-stop':
        if (skodaLnxCmd::stopAirConditioning()) {
            echo "Air conditioning has been stopped.\n";
            skodaLnxCmd::serverStatus("AC stop command sent.");
        } else {
            echo "An error occurred" . PHP_EOL;
            echo skodaLnxCmd::getErrorMsg() . PHP_EOL;
        }
        break;
    case 'charge':
    case 'charge-on':
        if (skodaLnxCmd::startCharging()) {
            if (skodaLnxCmd::getErrorMsg()) {
                echo skodaLnxCmd::getErrorMsg() . PHP_EOL ;
            }
            $msg = "Start charging command sent.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        } else {
            echo "An error occurred" . PHP_EOL;
            echo skodaLnxCmd::getErrorMsg() . PHP_EOL;
        }
        break;
    case 'charge-off':
        if (skodaLnxCmd::stopCharging()) {
            $msg = "Charging has been paused.";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        } else {
            echo "An error occurred" . PHP_EOL;
            echo skodaLnxCmd::getErrorMsg() . PHP_EOL;
        }
        break;
    case 'support':
        $d=skodaLnxCmd::getVehicleSupport();
        echo "Vehicle claim to support:\n";
        foreach ($d['functions'] as $v) {
            echo "* {$v}\n";
        }
        echo "\n";
        echo "Charge modes: ".PHP_EOL;
        foreach ($d['chargeModes'] as $v) {
            echo "* {$v}\n";
        }
        break;
    case 'target-soc':
    case 'charging-limit':
        if (!is_numeric($arg)) {
            $arg=80;
        }
        $arg=(int)$arg;
        $d = skodaLnxCmd::setChargingLimit($arg);
        if ($d) {
            $msg = "Charge limit set to $arg";
            echo $msg . PHP_EOL;
            skodaLnxCmd::serverStatus($msg);
        }
        break;

    case 'msg':
    case 'message':
        $d=skodaLnxCmd::getMsg();
        if (is_array($d)) {
            $ret = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            echo $ret . PHP_EOL;
        } else {
            echo json_encode(array('status_message' => null, 'status_level' => null, 'status_timestamp' => null, 'status_http_code' => null), JSON_PRETTY_PRINT);
        }
        break;

    default:
        echo "Unknown action: {$argv[1]}\n";
        echo "Valid actions: AC, heat, status, reset\n";
        exit(1);
}
