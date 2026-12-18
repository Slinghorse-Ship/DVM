<?php
declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use DomainException;
use GdImage;
use PDO;
use Kulturhus\Native\Cms\Media;
use Kulturhus\Native\Shared\{Access,Identity};
use Kulturhus\Native\Integration\StadtLandFunk\Connection;

/** 3:2 feed, with all text and the full source inside the central 4:3 thumbnail. */
final class StadtLandImage
{
    private const FONT = __DIR__.'/../../resources/fonts/liberation-serif/LiberationSerif-Bold.ttf';

    private static function fit(GdImage $im,string $text,int $x,int $y,int $w,int $h,int $max,int $color):void
    {
        for ($size=$max;$size>=30;$size-=2) {
            $lines=[]; $line='';
            foreach (preg_split('/\s+/u',trim($text)) as $word) {
                if (imagettfbbox($size,0,self::FONT,$word)[2]>$w) continue 2;
                $candidate=trim($line.' '.$word);
                if (imagettfbbox($size,0,self::FONT,$candidate)[2]>$w) {
                    $lines[]=$line;
                    $line=$word;
                } else $line=$candidate;
            }
            $lines[]=$line;
            $step=(int)ceil($size*1.52);
            if ($step*count($lines)>$h) continue;
            $base=$y+intdiv($h-$step*count($lines),2)+(int)round($size*1.15);
            foreach ($lines as $line) {
                imagettftext($im,$size,0,$x,$base,$color,self::FONT,$line);
                $base+=$step;
            }
            return;
        }
        throw new DomainException('Titel oder Ort passt nicht lesbar ins Veranstaltungsbild.');
    }

    private static function photo(GdImage $im,GdImage $src,int $w,int $h):void
    {
        $sw=imagesx($src); $sh=imagesy($src);
        // Use the photo's colours to fill the bleed without stretching the original.
        $bg=imagescale($src,64,64);
        for($i=0;$i<6;$i++) imagefilter($bg,IMG_FILTER_GAUSSIAN_BLUR);
        $bg=imagescale($bg,$w,$h,IMG_BILINEAR_FIXED);
        imagecopy($im,$bg,0,0,0,0,$w,$h);
        imagefilledrectangle($im,0,0,$w-1,$h-1,imagecolorallocatealpha($im,19,38,29,55));
        $pad=$w===1500?95:0;
        $scale=min(($w-95-$pad)/$sw,$h/$sh);
        $width=(int)round($sw*$scale); $height=(int)round($sh*$scale);
        imagecopyresampled($im,$src,95+intdiv($w-95-$pad-$width,2),intdiv($h-$height,2),0,0,$width,$height,$sw,$sh);
    }

    public static function canvas(PDO $db,Access $access,string $root,array $page,string $slot):GdImage
    {
        $club=$access->club();
        $identity=Identity::forClub($db,$club);
        $info=EventNews::message($page,$identity['origin'],$slot);
        $cover=$page['media_ids'][0]??'';
        if (!$cover) throw new DomainException('Veranstaltungsbild fehlt.');
        $refs=array_filter([$cover,$identity['logo_id']]);
        $usage=ImageUsage::capture($db,$club,$refs,'social');
        ImageUsage::guard($db,$club,$usage,'social');
        $plan=ImageAttribution::plan($usage,1350);
        $plan['y']=1000-$plan['height'];
        $plan['x']=104;
        $h=$plan['y'];
        $media=new Media($db,$access,$root);
        $src=imagecreatefromstring(file_get_contents($media->variant($cover,'large')['path']));
        if (!$src) throw new DomainException('Veranstaltungsbild nicht lesbar.');
        $im=imagecreatetruecolor(1500,1000);
        $dark=imagecolorallocate($im,19,38,29); $cream=imagecolorallocate($im,247,240,223);
        $yellow=imagecolorallocate($im,244,184,63); $red=imagecolorallocate($im,176,54,33);
        imagefill($im,0,0,$cream);
        $wide=imagesx($src)/imagesy($src)>1.24;
        $w=$wide?1500:min(776,95+(int)round($h*imagesx($src)/imagesy($src)));
        $ph=$wide?(int)round($h*0.52):$h;
        self::photo($im,$src,$w,$ph);
        $x=$wide?104:$w+42;
        $y=$wide?$ph:0;
        $tw=1396-$x;
        $title=$info['event'];
        $place=$info['place'];
        if (preg_match('/^(.+?)\s+[–—]\s+((?:SCHÜTZENPLATZ|GEMEINDEZENTRUM|OBERSCHULE) .+)$/u',$title,$m) && mb_strtoupper($title)===$title) {
            $title=str_replace(' Der ',' der ',mb_convert_case($m[1],MB_CASE_TITLE,'UTF-8'));
            $place=mb_convert_case($m[2],MB_CASE_TITLE,'UTF-8').', '.$place;
        }
        $label=match($slot){'d0'=>'HEUTE','d7'=>'IN 7 TAGEN',default=>'TERMIN'};
        $when=$info['date'].'  ·  '.$info['time'].' Uhr';
        if ($wide) {
            imagefilledrectangle($im,0,$y,1499,$y+115,$yellow);
            self::fit($im,$label,$x,$y,385,116,46,$red);
            self::fit($im,$when,$x+410,$y,880,116,53,$dark);
            $remaining=$h-$y-116;
            $head=(int)round($remaining*.60);
            self::fit($im,$title,$x,$y+116,$tw,$head,66,$dark);
            imagefilledrectangle($im,0,$y+116+$head,1499,$h-1,$dark);
            self::fit($im,$place,$x,$y+116+$head,$tw,$remaining-$head-8,46,$cream);
        } else {
            $offset=0;
            if ($identity['logo_id']) {
                $logo=imagecreatefromstring(file_get_contents($media->variant($identity['logo_id'],'thumb')['path']));
                $scale=min(144/imagesx($logo),100/imagesy($logo));
                imagecopyresampled($im,$logo,$x,32,0,0,(int)(imagesx($logo)*$scale),(int)(imagesy($logo)*$scale),imagesx($logo),imagesy($logo));
                $offset=164;
            }
            self::fit($im,$identity['name'],$x+$offset,14,$tw-$offset,138,39,$dark);
            imagefilledrectangle($im,$w,166,1499,282,$yellow);
            self::fit($im,$label,$x,166,$tw,116,55,$red);
            $bar=(int)round($h*.64);
            self::fit($im,$title,$x,300,$tw,$bar-310,66,$dark);
            imagefilledrectangle($im,$w,$bar,1499,$h-1,$dark);
            self::fit($im,$when,$x,$bar+8,$tw,110,48,$yellow);
            self::fit($im,$place,$x,$bar+118,$tw,$h-$bar-144,43,$cream);
        }
        ImageAttribution::draw($im,$plan);
        return $im;
    }

    public static function upload(PDO $db,Access $access,string $root,array $page,string $slot,Connection $connection,string $binding):array
    {
        $im=self::canvas($db,$access,$root,$page,$slot);
        $fp=tmpfile();
        if (!$fp) throw new DomainException('Temporäre Bilddatei fehlt.');
        try {
            if (!imagejpeg($im,$fp,94) || !fflush($fp)) throw new DomainException('JPEG fehlt.');
            $path=stream_get_meta_data($fp)['uri'];
            return $connection->upload($access,$binding,$path,hash_file('sha256',$path));
        } finally { fclose($fp); }
    }
}
