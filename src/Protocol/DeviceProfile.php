<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

final class DeviceProfile
{
    private const string VERSION = '^v[0-9]+\.[0-9]+\.[0-9]+(-r[0-9]+)?$';
    private const string SYSTEM = '^(Android( [0-9]+)?|iOS|macOS|Windows|Linux|Chrome OS)$';
    private const string MODEL = '^[A-Za-z0-9][-A-Za-z0-9 ._()+]{0,63}$';

    public static function schema(bool $stored = true): array
    {
        $version = ['type'=>'string','pattern'=>self::VERSION,'maxLength'=>32];
        $fields = [
            'client'=>['enum'=>['android','browser','standalone']],
            'web_version'=>$version,
            'notifications'=>['enum'=>['granted','denied','default','unavailable','unknown']],
            'capabilities'=>['type'=>'array','items'=>['enum'=>['microphone','share','push']], 'maxItems'=>3],
        ];
        if ($stored) {
            $fields['push_registered'] = ['type'=>'boolean'];
            $fields['synced_at'] = ['type'=>'string','format'=>'date-time','pattern'=>'Z$'];
        }
        return ['type'=>'object','additionalProperties'=>false,'required'=>array_keys($fields),
            'properties'=>$fields + [
                'model'=>['type'=>'string','maxLength'=>64,'pattern'=>self::MODEL],
                'system'=>['type'=>'string','maxLength'=>24,'pattern'=>self::SYSTEM],
                'apk_version'=>$version,
            ]];
    }

    public static function check(stdClass $report): void
    {
        $schema = self::schema(false);
        Contract::declaration($schema, $report);
        foreach ($schema['properties'] as $name => $rule) {
            if (isset($rule['pattern'], $report->$name) && !preg_match('/'.$rule['pattern'].'/D', $report->$name)) {
                throw Fault::invalid();
            }
        }
        if (count(array_unique($report->capabilities)) !== count($report->capabilities)
            || ($report->client !== 'android' && (isset($report->apk_version) || isset($report->model)))
            || ($report->client === 'android' && isset($report->system) && !str_starts_with($report->system, 'Android'))) {
            throw Fault::invalid();
        }
    }
}
