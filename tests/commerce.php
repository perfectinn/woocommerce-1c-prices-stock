<?php
declare(strict_types=1);
// Only synthetic data. No WordPress installation or database required.
if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__.'/');
function wp_html_excerpt(string $text,int $limit): string {return substr($text,0,$limit);}
require dirname(__DIR__).'/Compatibility.php';
require dirname(__DIR__).'/CommerceML.php';

function check(bool $condition, string $test): void {
    if (!$condition) throw new RuntimeException("Failed: ".$test);
    echo "PASS $test\n";
}
function parseSample(string $xml,string $scope='',bool $sku=false): array {
    $in=tmpfile();
    $out=tmpfile();
    fwrite($in,$xml);
    fflush($in);
    $p=new WC1CSync\CommerceML($scope,$sku);
    $p->prepare(stream_get_meta_data($in)['uri'],'retail',$out);
    rewind($out);
    $rows=[];
    while (($line=fgets($out))!==false) $rows[]=json_decode($line,true,8,JSON_THROW_ON_ERROR);
    return [$p,$rows];
}
$xml=<<<'XML'
<КоммерческаяИнформация xmlns="urn:1C.ru:commerceml_2">
  <ТипыЦен><ТипЦены><Ид>retail</Ид><Наименование>Розница</Наименование><Валюта>RUB</Валюта></ТипЦены></ТипыЦен>
  <Склады><Склад><Ид>A</Ид><Наименование>Первый</Наименование></Склад></Склады>
  <Предложения>
    <Предложение><Ид>Shoe#42</Ид><Свойство><Ид>ignored</Ид></Свойство><Количество>100</Количество>
      <Склад ИдСклада="A" КоличествоНаСкладе="5"/><Склад ИдСклада="B" КоличествоНаСкладе="-2"/>
      <Цены>
        <Цена><ИдТипаЦены>other</ИдТипаЦены><ЦенаЗаЕдиницу>1</ЦенаЗаЕдиницу></Цена>
        <Цена><ИдТипаЦены>retail</ИдТипаЦены><ЦенаЗаЕдиницу>120,50</ЦенаЗаЕдиницу><Валюта>RUB</Валюта></Цена>
      </Цены>
    </Предложение>
    <Предложение><Ид>simple</Ид><Количество>0</Количество>
      <Цены><Цена><ИдТипаЦены>retail</ИдТипаЦены><ЦенаЗаЕдиницу>0</ЦенаЗаЕдиницу></Цена></Цены>
    </Предложение>
    <Предложение><Ид>price-only</Ид><Цены><Цена><ИдТипаЦены>retail</ИдТипаЦены><ЦенаЗаЕдиницу>40</ЦенаЗаЕдиницу></Цена></Цены></Предложение>
  </Предложения>
</КоммерческаяИнформация>
XML;
[$p,$all]=parseSample($xml);
check($all[0]===['shoe#42',3,['120.50','RUB']],'exact variation, warehouse sum, selected price');
check($p->warehouses['a']['name']==='Первый' && $p->types['retail']['count']===3,'directories');
check($all[1]===['simple',0,null] && $p->counts['zero_prices']===1,'explicit zero stock, skip zero price');
check($all[2][1]===null,'price only');
[$p,$one]=parseSample($xml,'a');
check($one[0][1]===5 && $p->counts['other_warehouse']===1,'single warehouse, no aggregate fallback');
[$p,$two]=parseSample($xml,'b');
check($two[0][1]===0 && $p->counts['negative']===1,'negative balance');
[$p,$missing]=parseSample($xml,'missing');
check($missing[0][1]===null && $missing[0][2]!==null,'preserve quantity for missing warehouse');
foreach (['duplicate'=>str_replace('simple','shoe#42',$xml),'partial'=>substr($xml,0,-12),'DTD'=>'<!DOCTYPE test>'.$xml] as $case=>$bad) {
    $failed=false;
    try { parseSample($bad); } catch (RuntimeException $e) { $failed=true; }
    check($failed,$case);
}
$skuXML='<Предложения>
    <Предложение><Ид>A#1</Ид><Артикул>AB-42</Артикул><Количество>8</Количество></Предложение>
    <Предложение><Ид>A#2</Ид><Артикул>AB-43</Артикул><Количество>3</Количество></Предложение>
    <Предложение><Ид>unlinked</Ид><Количество>9</Количество></Предложение>
</Предложения>';
[, $ids]=parseSample($skuXML);
check($ids[0][0]==='a#1' && count($ids)===3,'full GUID by default');
[$p,$skus]=parseSample($skuXML,'',true);
check($skus===[['ab-42',8,null],['ab-43',3,null]] && $p->counts['invalid']===1,'SKU opt-in, no fallback');
$failed=false;
try { parseSample(str_replace('AB-43','AB-42',$skuXML),'',true); } catch (RuntimeException $e) { $failed=true; }
check($failed,'one SKU cannot address two variations');

function get_option($key,$default=false) { return $default; }
define('ARRAY_N','ARRAY_N');
require dirname(__DIR__).'/Sync.php';
$wpdb=new class {
    public string $postmeta='postmeta',$posts='posts',$last_error='';
    public function get_results($sql,$format) {
        return [[1,'a#1'],[2,'A#1'],[3,'A#2'],[3,'A#3'],[4,'A#4'],[4,'a#4']];
    }
};
$map=WC1CSync\Sync::lookup();
check($map===['a#1'=>0,'a#2'=>0,'a#3'=>0,'a#4'=>4],'conflict in either direction is blocked');
