<?php
// Collator: Han radical-stroke order (root) and the zh (pinyin), ja and ko Han collations
$locales = ['root', 'en', 'zh', 'zh_CN', 'ja', 'ja_JP', 'ko', 'ko_KR', 'ru'];
$chars = ['一', '丁', '七', '万', '丈', '三', '上', '下', '中', '乂', '亜', '唖', '阿', '啊', '吖', '我', '你', '好', '国',
    '學', '学', '日', '本', '語', '韓', '漢', '字', '伽', '佳', '價', '可', '家', '金', '李', '朴', '崔', '鄭', '龍', '龘',
    '𠀀', '𠀁', '𪚥', '𫝀', '𬺰', '𰀀', '丂', '㐀', '䶵', '鿿', '﨎', '﨏', '﨑', '갂', '가', '각', 'ᄀ', 'ㄱ', 'あ', 'ア',
    'a', 'A', 'z', 'ā', 'á', 'ǎ', 'à', 'ü', 'ǚ', 'я', '1', '9', ' ', '-', '〇', '々', '〻'];
foreach ($locales as $loc) {
    $c = new Collator($loc);
    echo "== $loc ", $c->getLocale(Locale::ACTUAL_LOCALE), "\n";
    $line = [];
    foreach ($chars as $i => $ch) {
        $line[] = bin2hex($c->getSortKey($ch));
        if (count($line) === 8) {
            echo implode(' ', $line), "\n";
            $line = [];
        }
    }
    echo implode(' ', $line), "\n";
    $sorted = $chars;
    $c->sort($sorted);
    echo implode(' ', $sorted), " ;\n";
}

// words
$zh = ['北京', '上海', '广州', '深圳', '天津', '重庆', '成都', '杭州', '南京', '武汉', '西安', '长沙', '阿里', '爱情', '中国',
    '中文', '中间', '张三', '李四', '王五', '赵六', '钱七', '孙八', '周九', '吴十', '郑', '冯', '陈', '褚', '卫', '蒋', '沈',
    '韩', '杨', '沈阳', '沈从文', '藏文', '西藏', '宝藏', 'Beijing', 'shanghai', '123', '行', '银行', '行走', '长江', '长大', '重要', '重复', '乐', '音乐', '快乐'];
$ja = ['東京', '大阪', '京都', '名古屋', '横浜', '神戸', '札幌', '福岡', '日本', '日本語', '漢字', 'ひらがな', 'カタカナ',
    'あい', 'アイ', 'いぬ', 'ねこ', '猫', '犬', '山田', '田中', '鈴木', '佐藤', '高橋', '渡辺', '伊藤', '一', '二', '三',
    '亜', '唖', '娃', '阿', 'Tokyo', 'ｱ', 'ｶﾀｶﾅ', '〇', '々'];
$ko = ['서울', '부산', '대구', '인천', '광주', '대전', '울산', '한국', '韓國', '漢字', '한자', '가', '伽', '佳', '可', '家',
    '각', '角', '覺', '간', '干', '間', '김', '金', '이', '李', '박', '朴', '최', '崔', '정', '鄭', '強', '江', '中', '一',
    '日', '月', 'Seoul', '123', 'ㄱ', 'ㅎ', '힣', '樂', '樂園', '樂天'];
foreach (['zh' => $zh, 'ja' => $ja, 'ko' => $ko, 'root' => $zh] as $loc => $words) {
    $c = new Collator($loc);
    $s = $words;
    $c->sort($s);
    echo "sort $loc: ", implode(' ', $s), " ;\n";
    $a = array_flip($words);
    $c->asort($a);
    echo "asort $loc: ", implode(',', $a), "\n";
    $c->setStrength(Collator::PRIMARY);
    $s = array_reverse($words);
    $c->sort($s);
    echo "primary $loc: ", implode(' ', $s), " ;\n";
}

// comparisons
$pairs = [['伽', '가'], ['家', '가'], ['加', '佳'], ['韓國', '한국'], ['中', '중'], ['阿', '啊'], ['阿', 'a'], ['一', '乙'],
    ['亜', 'あ'], ['日', 'に'], ['𠀀', '一'], ['﨎', '一'], ['丂', '七'], ['龘', '𠀀'], ['乐', '樂'], ['冯', '馮']];
foreach (['root', 'zh', 'ja', 'ko'] as $loc) {
    $c = new Collator($loc);
    $out = [];
    foreach ($pairs as [$x, $y]) {
        $out[] = $c->compare($x, $y);
    }
    $c->setStrength(Collator::PRIMARY);
    foreach ($pairs as [$x, $y]) {
        $out[] = $c->compare($x, $y);
    }
    echo "cmp $loc: ", implode(' ', $out), "\n";
}

// attributes with Han: shifted, upper first, numeric, identical
foreach (['zh', 'ja', 'ko'] as $loc) {
    $c = new Collator($loc);
    $c->setAttribute(Collator::ALTERNATE_HANDLING, Collator::SHIFTED);
    $c->setStrength(Collator::QUATERNARY);
    echo "shifted $loc: ", bin2hex($c->getSortKey('中-国 a')), ' ', bin2hex($c->getSortKey('伽 가')), "\n";
    $c = new Collator($loc);
    $c->setAttribute(Collator::CASE_FIRST, Collator::UPPER_FIRST);
    $c->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
    echo "upper $loc: ", bin2hex($c->getSortKey('A中12伽')), "\n";
    $c->setStrength(Collator::IDENTICAL);
    echo "identical $loc: ", bin2hex($c->getSortKey('中国伽')), "\n";
}

// digests over the Han characters: every one of URO / Ext A, every 7th of the supplementary blocks
$cps = array_merge(range(0x3400, 0x4DBF), range(0x4E00, 0x9FFF), range(0xFA0E, 0xFA29), range(0x20000, 0x323AF, 7));
foreach (['root', 'zh', 'ja', 'ko'] as $loc) {
    $c = new Collator($loc);
    $h = '';
    $n = 0;
    foreach ($cps as $cp) {
        $ch = mb_chr($cp, 'UTF-8');
        if ($ch === false) {
            continue;
        }
        $h .= $c->getSortKey($ch) . "\n";
        $n++;
    }
    echo "digest $loc: $n ", md5($h), "\n";
    // the order of the URO
    $uro = [];
    for ($cp = 0x4E00; $cp <= 0x9FFF; $cp += 3) {
        $uro[] = mb_chr($cp, 'UTF-8');
    }
    $c->sort($uro);
    echo "order $loc: ", md5(implode('', $uro)), ' ', implode('', array_slice($uro, 0, 12)), ' ', implode('', array_slice($uro, -12)), " ;\n";
}
