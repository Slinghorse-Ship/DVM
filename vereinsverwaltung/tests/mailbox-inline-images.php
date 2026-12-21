<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Verein\Communication\MailboxHtml;
use Kulturhus\Native\Communication\Mail\Mime;

function expectPreview(bool $pass):void{if(!$pass)throw new RuntimeException('Unexpected mail preview');}
$image=imagecreatetruecolor(300,200);
ob_start();imagejpeg($image);$jpeg=ob_get_clean();
$body=static fn($type,$bytes)=>"From: Sender <sample@example.invalid>\r\nSubject: Preview\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n".quoted_printable_encode('<html><body>Erster Absatz<img src="data:'.$type.';base64,'.base64_encode($bytes).'"><img src="https://example.invalid/photo"><p>Letzter Absatz</p></body></html>');
$large=$jpeg.str_repeat('x',805000);
$raw=$body('image/jpeg',$large);
$view=MailboxHtml::document($raw);
expectPreview(str_contains($view,'data:image/jpeg;base64,'.base64_encode($large)));
expectPreview(!str_contains($view,'https://example.invalid/photo'));
expectPreview(str_contains(MailboxHtml::document($raw,true),'https://example.invalid/photo'));
$text=Mime::mailbox($raw);
expectPreview($text['readable']&&str_contains($text['text'],'Erster Absatz')&&str_contains($text['text'],'Letzter Absatz')&&strlen($text['text'])<100);
foreach([['image/png',$large],['image/svg+xml',$large],['image/jpeg',str_repeat('x',805000)],['image/jpeg',$jpeg.str_repeat('x',2100000)]]as[$type,$bytes]){
    $html=MailboxHtml::document($body($type,$bytes));
    expectPreview(str_contains($html,'Letzter Absatz')&&!str_contains($html,'data:image/'));
}
expectPreview(!Mime::mailbox("Content-Type: text/html\r\n\r\n".str_repeat('x',262145))['readable']);
echo "PASS inline image and text preview\n";
