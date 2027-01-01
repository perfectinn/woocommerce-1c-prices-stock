<?php
declare(strict_types=1);
namespace WC1CSync;

defined('ABSPATH') || exit;

/** Предложения CommerceML. Работаем с одним предложением за раз. */
final class CommerceML {
    public array $types = [];
    public array $warehouses = [];
    public function __construct(private string $selected = '', private bool $sku = false, private array $rules = []) {}
    public array $counts = ['offers'=>0,'with_price'=>0,'with_stock'=>0,'invalid'=>0,'duplicates'=>0,'zero_prices'=>0,'negative'=>0,'other_warehouse'=>0];
    public string $kind='unknown';
    private array $seen = [];
    private array $identifiers=[];
    public array $conflicts=[];
    private array $newCards=[];
    private array $skuOwners = [];

    public static function guid(string $raw): string {
        return strtolower(trim($raw));
    }

    private static function nodes(\DOMElement $node, string $names): array {
        $result = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && in_array($child->localName, explode('|',$names),true)) {
                $result[] = $child;
            }
        }
        return $result;
    }

    private static function field(\DOMElement $node, string $names): ?string {
        $values = self::nodes($node,$names);
        if (count($values)>1) return '';
        return $values ? trim($values[0]->textContent) : null;
    }

    private static function number(?string $text): ?string {
        $text = str_replace(',', '.', trim((string)$text));
        if (!preg_match('/^\d{1,10}(?:\.\d{1,8})?$/D',$text)) return null;
        return $text;
    }

    private function warehouse(\DOMElement $s): string {
        $raw = $s->getAttribute('ИдСклада') ?: $s->getAttribute('WarehouseId');
        $id = self::guid($raw ?: (string)self::field($s,'Ид|ИдСклада|Id'));
        if (strlen($id)>150) throw new \RuntimeException('Некорректный идентификатор склада.');
        if ($id!=='') {
            $this->warehouses[$id] ??= ['name'=>'','count'=>0];
            if (count($this->warehouses)>500) throw new \RuntimeException('Слишком много складов в пакете.');
        }
        return $id;
    }

    private function qty(\DOMElement $node): int|false|null {
        $parts = [];
        foreach (self::nodes($node,'Склад|Warehouse') as $s) {
            $id = $this->warehouse($s);
            $n = self::field($s,'КоличествоНаСкладе|Количество|Quantity');
            foreach (['КоличествоНаСкладе','Количество','Quantity'] as $attr) {
                if ($s->hasAttribute($attr)) {
                    $n = $s->getAttribute($attr);
                    break;
                }
            }
            $parts[] = [$id,$n];
        }
        if ($parts && self::nodes($node,'Остатки')) return false;
        foreach (self::nodes($node,'Остатки') as $group) {
            foreach (self::nodes($group,'Остаток') as $item) {
                $warehouse = self::nodes($item,'Склад')[0] ?? $item;
                $parts[] = [$this->warehouse($warehouse),
                    self::field($warehouse,'Количество|КоличествоНаСкладе') ?? self::field($item,'Количество')];
            }
        }
        if (!$parts) {
            $total = self::field($node,'Количество|Quantity');
            if ($total === null) return null;
            $parts[] = ['', $total];
        }
        $mode=$this->rules['scope'] ?? 'single';
        $stores=$this->rules['stores'] ?? [];
        $used = [];
        $sum = null;
        foreach ($parts as [$id,$part]) {
            if ($id!=='') ++$this->warehouses[$id]['count'];
            if ($mode!=='single' && ($id==='' || (in_array($id,$stores,true)!==($mode==='include')))) continue;
            if ($this->selected!=='' && $id!==$this->selected) continue;
            if ($id!=='' && isset($used[$id])) return false;
            $used[$id] = true;
            $n = str_replace(',', '.', trim((string)$part));
            if (!preg_match('/^-?\d{1,10}(?:\.0+)?$/D',$n)) return false;
            $sum = ($sum ?? 0) + (int)$n;
            if (abs($sum)>2147483647) return false;
        }
        if ($sum===null || ($mode==='include' && array_diff($stores,array_keys($used)))) {
            ++$this->counts['other_warehouse'];
            return null;
        }
        if ($sum<0) {
            ++$this->counts['negative'];
            return 0;
        }
        return max(0,$sum-($this->rules['reserve'] ?? 0));
    }

    private function offer(\DOMElement $node, string $type,bool $catalog=false): ?array {
        ++$this->counts['offers'];
        $id = self::guid((string)self::field($node,$this->sku ? 'Артикул|Article|SKU' : 'Ид|Id'));
        $qty = $catalog ? null : $this->qty($node);
        if ($qty===false) {
            ++$this->counts['invalid'];
            $qty = null;
        }
        if ($qty!==null) ++$this->counts['with_stock'];
        $matches = [];
        $hasPrice = false;
        foreach (($catalog ? [] : self::nodes($node,'Цены|Prices')) as $group) {
            foreach (self::nodes($group,'Цена|Price') as $price) {
                $key = self::guid((string)self::field($price,'ИдТипаЦены|PriceTypeId'));
                $hasPrice = true;
                if (!$key || strlen($key)>150) {
                    ++$this->counts['invalid'];
                    continue;
                }
                $this->types[$key] ??= ['name'=>'','currency'=>'','count'=>0];
                ++$this->types[$key]['count'];
                if ($key!==$type) continue;
                $matches[] = [
                    self::number(self::field($price,'ЦенаЗаЕдиницу|UnitPrice')),
                    self::field($price,'Валюта|Currency') ?? '',
                    self::number(self::field($price,'Коэффициент|Coefficient') ?? '1')
                ];
            }
        }
        if ($hasPrice) ++$this->counts['with_price'];
        $price = null;
        if ($matches) {
            [$n,$currency,$factor] = $matches[0];
            if (count($matches)===1 && $n!==null && (float)$n===0.0) {
                ++$this->counts['zero_prices'];
            } elseif (count($matches)!==1 || (float)$n<=0 || (float)$factor!==1.0) {
                ++$this->counts['invalid'];
            } else {
                $price = [$n,$currency];
            }
        }
        if ($id==='' || strlen($id)>255) {
            ++$this->counts['invalid'];
            return null;
        }
        if ($this->sku) {
            $guid=self::guid((string)self::field($node,'Ид|Id'));
            if (isset($this->skuOwners[$id]) && $this->skuOwners[$id]!==$guid) {
                throw new \RuntimeException('Один артикул указан для разных позиций. Используйте полный GUID.');
            }
            $this->skuOwners[$id]=$guid;
        }
        if ($qty===null && !$price && (empty($this->rules['drafts']) || !self::field($node,'Наименование|Name'))) return null;
        if ($catalog && isset($this->newCards[$id])) throw new \RuntimeException('Повторяется GUID товара в каталоге.');
        if ($catalog) $this->newCards[$id]=true;
        $mask = ($qty!==null ? 1:0) | ($price ? 2:0);
        if (($this->seen[$id] ?? 0) & $mask) {
            ++$this->counts['duplicates'];
            throw new \RuntimeException('Повторяются остатки или цены одного идентификатора. Проверьте выгрузку.');
        }
        $this->seen[$id] = ($this->seen[$id] ?? 0) | $mask;
        $row=[$id,$qty,$price];
        if ($this->rules && !$this->sku && ($this->rules['source'] ?? '')==='direct') {
            $sku=trim((string)self::field($node,'Артикул|Article|SKU'));
            $barcode=trim((string)self::field($node,'Штрихкод|Barcode|GTIN|EAN'));
            $row[]=[
                'name'=>wp_html_excerpt((string)self::field($node,'Наименование|Name'),160),
                'sku'=>$sku,'barcode'=>$barcode,
                'unsafe'=>strlen($sku)>150 || strlen($barcode)>64 || count(self::nodes($node,'Штрихкод|Barcode|GTIN|EAN'))>1
                    || count(self::nodes($node,'Артикул|Article|SKU'))>1,
            ];
            foreach (['sku','barcode'] as $field) {
                if ($row[3][$field]==='' || $row[3]['unsafe']) continue;
                $key=$field.':'.self::guid($row[3][$field]);
                if (isset($this->identifiers[$key]) && $this->identifiers[$key]!==$id) {
                    $this->conflicts[$id]=$this->conflicts[$this->identifiers[$key]]=true;
                }
                $this->identifiers[$key]=$id;
            }
            if ($row[3]['unsafe']) $row[3]=['unsafe'=>true,'sku'=>'','barcode'=>'','name'=>''];
        }
        return $row;
    }

    // Сначала проверяем весь пакет. При оборванном XML очередь записи не запускается.
    public function prepare(string $path, string $type, $out): void {
        $old = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new \XMLReader();
        try {
            if (!$reader->open($path,null,LIBXML_NONET | LIBXML_COMPACT)) {
                throw new \RuntimeException('Не удалось прочитать XML.');
            }
            $warehouseDepth = null;
            $productsDepth = null;
            while ($reader->read()) {
                if ($reader->nodeType===\XMLReader::ELEMENT && in_array($reader->localName,
                    ['КоммерческаяИнформация','ПакетПредложений','Предложения','ИзмененияПакетаПредложений','Offers'],true)) {
                    $flag=$reader->getAttribute('СодержитТолькоИзменения') ?? $reader->getAttribute('ContainsOnlyChanges');
                    if ($reader->localName==='ИзмененияПакетаПредложений') $this->kind='partial';
                    if ($flag!==null && $this->kind!=='partial') {
                        $this->kind=in_array(strtolower(trim($flag)),['false','0','нет','Нет','НЕТ'],true)?'full':'partial';
                    }
                }
                if ($reader->nodeType===\XMLReader::ELEMENT && in_array($reader->localName,['СодержитТолькоИзменения','ContainsOnlyChanges'],true)
                    && $this->kind!=='partial') {
                    $this->kind=in_array(strtolower(trim($reader->readString())),['false','0','нет','Нет','НЕТ'],true)?'full':'partial';
                }
                if ($productsDepth!==null && $reader->depth<=$productsDepth) $productsDepth=null;
                if ($reader->nodeType===\XMLReader::ELEMENT && $reader->localName==='Товары' && !empty($this->rules['drafts'])) {
                    $productsDepth=$reader->depth;
                    continue;
                }
                if ($warehouseDepth!==null && $reader->depth<=$warehouseDepth) $warehouseDepth = null;
                if ($reader->nodeType===\XMLReader::ELEMENT && $reader->localName==='Склады') {
                    $warehouseDepth = $reader->depth;
                    continue;
                }
                if ($warehouseDepth!==null && $reader->nodeType===\XMLReader::ELEMENT
                    && $reader->depth===$warehouseDepth+1 && $reader->localName==='Склад') {
                    $warehouse = @$reader->expand();
                    if (!$warehouse instanceof \DOMElement) throw new \RuntimeException('Повреждено описание склада.');
                    $id = $this->warehouse($warehouse);
                    if ($id!=='') $this->warehouses[$id]['name'] = wp_html_excerpt((string)self::field($warehouse,'Наименование'),100);
                    unset($warehouse);
                    continue;
                }
                if ($reader->nodeType===\XMLReader::DOC_TYPE) throw new \RuntimeException('DTD запрещён.');
                if ($reader->nodeType!==\XMLReader::ELEMENT) continue;
                $catalog=$productsDepth!==null && $reader->depth===$productsDepth+1 && $reader->localName==='Товар';
                if (!$catalog && !in_array($reader->localName,['ТипЦены','Предложение','Offer'],true)) continue;
                $node = @$reader->expand();
                if (!$node instanceof \DOMElement) throw new \RuntimeException('Повреждён фрагмент XML.');
                if ($node->localName==='ТипЦены') {
                    $id = self::guid((string)self::field($node,'Ид'));
                    if ($id && strlen($id)<=150) {
                        $this->types[$id] = [
                            'name'=>wp_html_excerpt((string)self::field($node,'Наименование'),120),
                            'currency'=>self::field($node,'Валюта') ?? '',
                            'count'=>$this->types[$id]['count'] ?? 0,
                        ];
                    }
                } else {
                    $item = $this->offer($node,$type,$catalog);
                    if ($item) {
                        $line = json_encode($item,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
                        if (fwrite($out,$line)!==strlen($line)) throw new \RuntimeException('Недостаточно места для пакета.');
                    }
                }
                if (count($this->types)>250) throw new \RuntimeException('В файле слишком много типов цен.');
                unset($node);
            }
            foreach (libxml_get_errors() as $error) {
                if ($error->level>=LIBXML_ERR_ERROR) throw new \RuntimeException('Ошибка XML в строке '.$error->line.'. Нужен один целый документ CommerceML.');
            }
            if (!$this->counts['offers']) throw new \RuntimeException('В XML нет предложений. Выберите offers, prices или rests.');
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }
}
