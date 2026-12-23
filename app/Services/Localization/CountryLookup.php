<?php
namespace App\Services\Localization;
class CountryLookup
{
    public function country(string $ip): ?string
    {
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return null;
        $packed=inet_pton($ip);if($packed===false)return null;$length=strlen($packed);$recordSize=$length*2+2;
        $path=storage_path('app/geoip/country-v'.($length===4?'4':'6').'.bin');
        if(!is_file($path)||filesize($path)%$recordSize!==0)return null;
        $file=fopen($path,'rb');if(!$file)return null;
        try{$low=0;$high=intdiv(filesize($path),$recordSize)-1;
            while($low<=$high){$mid=intdiv($low+$high,2);fseek($file,$mid*$recordSize);$record=fread($file,$recordSize);if(strlen($record)!==$recordSize)return null;
                $start=substr($record,0,$length);$end=substr($record,$length,$length);
                if(strcmp($packed,$start)<0)$high=$mid-1;elseif(strcmp($packed,$end)>0)$low=$mid+1;else{$country=substr($record,-2);return preg_match('/^[A-Z]{2}$/',$country)?$country:null;}
            }return null;
        }finally{fclose($file);}
    }
}
