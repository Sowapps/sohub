<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\FormAttachment;
use Sowapps\SoHub\Link\SubmissionRequest;
use Sowapps\SoHub\Protocol\{Contract,Fault, Form, Operation};

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $valid, string $case): void
{
    if (!$valid) throw new RuntimeException($case);
}

function refuses(string $case, callable $call): void
{
    try {
        $call();
    } catch (Fault $fault) {
        check($fault->status === 400 && $fault->reason === 'invalid_input', $case);
        return;
    }
    throw new RuntimeException("Unexpected acceptance: $case");
}

function wire(mixed $value): mixed
{
    return json_decode(json_encode($value, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
}

function field(string $id, string $kind, array $extras = []): array
{
    return $extras + ['id'=>$id, 'label'=>ucfirst($id), 'kind'=>$kind, 'required'=>true];
}

function answers(array $items): array
{
    $result = [];
    foreach ($items as $id=>$values) $result[] = (object) ['id'=>$id,'values'=>(array) $values];
    return $result;
}

$file = '019a8063-25a4-74fc-878c-239f9163b928';
$other = '019a8063-25a4-74fc-878c-239f9163b929';
$yes = ['id'=>'confirm','op'=>'eq','value'=>'true'];
$selected = ['id'=>'tags','op'=>'contains','value'=>'two'];
$question = [
    field('confirm','boolean', [
        'labels'=>['en'=>'Confirm','fr'=>'Confirmer'], 'help'=>'Choose a value.', 'defaults'=>['true'], 'review'=>true,
        'blocks'=>[
            ['kind'=>'markdown','text'=>"**Example**\n[More](https://example.test/)"],
            ['kind'=>'callout','title'=>'Note','text'=>'No uploads until you choose a file.'],
            ['kind'=>'card','title'=>'First','text'=>'Fill in the details.'],
            ['kind'=>'slide','text'=>'Review your answer.'],
        ],
    ]),
    field('tags','multiple', ['cards'=>true, 'choices'=>[
        ['value'=>'one','label'=>'One','labels'=>['en'=>'One','fr'=>'Un']],
        ['value'=>'two','label'=>'Two','visible_if'=>$yes],
        ['value'=>'three','label'=>'Three'],
    ],'min'=>'1','max'=>'2','searchable'=>true,'defaults'=>['one']]),
    field('name','text',['min'=>'2','max'=>'15','placeholder'=>'Ada','page'=>2]),
    field('note','textarea',['visible_if'=>['all'=>[$yes,$selected]],'page'=>2]),
    field('mail','email',['enabled_if'=>['any'=>[$yes,$selected]],'page'=>2]),
    field('site','url',['required'=>false,'required_if'=>$yes,'page'=>2]),
    field('phone','tel',['required'=>false,'page'=>2]),
    field('fee','number',['min'=>'-0.1','max'=>'4','step'=>'0.1','defaults'=>['0.3'],'page'=>3]),
    field('day','date',['min'=>'2024-01-01','max'=>'2024-12-31','page'=>3]),
    field('start','time',['min'=>'08:00','max'=>'18:00','page'=>3]),
    field('color','single',['options'=>['red','blue'],'defaults'=>['red'],'page'=>3]),
    field('count','slider',['min'=>'0','max'=>'8','step'=>'2','page'=>3]),
    field('attachment','file',['min'=>'1','max'=>'2','page'=>4]),
    field('other','text',['visible_if'=>['not'=>['id'=>'attachment','op'=>'set']],'page'=>4]),
];
$values = ['confirm'=>'true','tags'=>['two','one'],'name'=>'Ada','note'=>"1\n\t\"2\"",
    'mail'=>'a@example.test','site'=>'https://example.test/a','phone'=>'+33 (0)1 23.45-67',
    'fee'=>'0.3','day'=>'2024-02-29','start'=>'08:00','color'=>'red','count'=>'2','attachment'=>[$file,$other]];
$expected = <<<TEXT
Confirm: "true"
Tags: "one", "two"
Name: "Ada"
Note: "1\\n\\t\\"2\\""
Mail: "a@example.test"
Site: "https://example.test/a"
Phone: "+33 (0)1 23.45-67"
Fee: "0.3"
Day: "2024-02-29"
Start: "08:00"
Color: "red"
Count: "2"
Attachment: "$file", "$other"
TEXT;
$content = ['type'=>'text','version'=>1,'text'=>'Example','form'=>$question];
$request = ['request_id'=>$file,'expires_at'=>'2030-01-01T10:00:00Z',
    'input'=>['target'=>['kind'=>'contact_point','id'=>$other],'content'=>$content]];
Contract::input(Operation::Send, wire($request));
Contract::input(Operation::Send, wire(['input'=>['in_reply_to'=>$other,'content'=>[
    'type'=>'text','version'=>1,'text'=>$expected,'answers'=>answers($values)]]] + $request));
$form = wire($question);
Form::definition($form);
check(Form::render($form, array_reverse(answers($values))) === $expected, 'All types in declaration order');
$short = ['confirm'=>'false','tags'=>['one']] + array_diff_key($values, array_flip(['mail','site','phone','note']));
$rendered = Form::render($form, answers($short));
check(str_contains($rendered, "Site: (no answer)\nPhone: (no answer)") && !str_contains($rendered, 'Mail:')
    && !str_contains($rendered, 'Note:') && !str_contains($rendered, 'Other:'), 'Hidden and optional fields');

$button = field('action','single',['options'=>['Send'],'action'=>['key'=>'ticket','version'=>1]]);
$legacy = [field('color','single',['options'=>['red','blue']]), field('name','text')];
$valid = [$legacy,$question,[$button,...$legacy], [field('key','text',['required'=>false]),
    field('v','text',['enabled_if'=>['id'=>'key','op'=>'ne','value'=>'skip']])]];
foreach ($valid as $case) Form::definition(wire($case));
check(Form::render(wire($legacy), answers(['name'=>'Ada','color'=>'blue'])) === "Color: \"blue\"\nName: \"Ada\"",
    'Legacy choices remain readable');

$invalid = [
    'cards on non-choice'=>[field('name','text',['cards'=>true])],
    'cycle'=>[field('confirm','boolean',['visible_if'=>$yes])],
    'future'=>[field('first','text',['enabled_if'=>$yes]),$question[0]],
    'unknown'=>[$question[0],field('other','text',['required_if'=>$selected])],
    'mixed group'=>[$question[0],field('other','text',['required_if'=>['all'=>[$yes],'value'=>'x']])],
    'recursive group'=>[$question[0],field('other','text',['required_if'=>['not'=>['not'=>$yes]]])],
    'impossible value'=>[$question[0],field('other','text',['enabled_if'=>['value'=>'maybe']+$yes])],
    'operand on set'=>[$question[0],field('other','text',['enabled_if'=>['op'=>'set']+$yes])],
    'duplicate'=>[$legacy[0],$legacy[0]],
    'unknown key'=>[field('a','text',['code'=>'run'])],
    'optional default null'=>[field('a','text',['defaults'=>null])],
    'required type'=>[field('a','text',['required'=>1])],
    'line break'=>[field('a','text',['label'=>"Read\nthis"])],
    'disguised command'=>[field('a','text',['labels'=>['en'=>'OK','fr'=>' /go']])],
    'invisible'=>[field('a','text',['help'=>"ok\u{202e}"])],
    'HTML'=>[field('a','text',['blocks'=>[['kind'=>'card','text'=>'<script>']]])],
    'script link'=>[field('a','text',['blocks'=>[['kind'=>'markdown','text'=>'[x](javascript:bad)']]])],
    'wrong page'=>[field('a','text',['page'=>2])],
    'skipped page'=>[$legacy[0],field('a','text',['page'=>3])],
    'second review'=>[$legacy[0],field('a','text',['review'=>true])],
    'duplicate value'=>[field('a','multiple',['choices'=>[['value'=>'X','label'=>'A'],['value'=>'X','label'=>'B']]])],
    'duplicate translation'=>[field('a','single',['choices'=>[['value'=>'X','label'=>'A'],
        ['value'=>'Y','label'=>'B','labels'=>['en'=>'B','fr'=>'A']]]])],
    'ambiguous choices'=>[['choices'=>[['value'=>'x','label'=>'A'],['value'=>'y','label'=>'B']]]+$legacy[0]],
    'unknown default'=>[['defaults'=>['green']]+$legacy[0]],
    'file default'=>[field('a','file',['defaults'=>[$file]])],
    'wrong date'=>[field('a','date',['min'=>'2023-02-29'])],
    'time zone'=>[field('a','time',['defaults'=>['12:00Z']])],
    'inverted bounds'=>[field('a','number',['min'=>'3','max'=>'-1'])],
    'negative step'=>[field('a','number',['step'=>'-0.01'])],
    'step mismatch'=>[field('a','slider',['min'=>'0','max'=>'4','step'=>'2','defaults'=>['1']])],
    'missing slider bounds'=>[field('a','slider')],
    'length'=>[field('a','text',['max'=>'0'])],
    'not a choice'=>[field('a','textarea',['searchable'=>true])],
    'button override'=>[['defaults'=>['Send']]+$button],
    'button GO'=>[['options'=>['GO']]+$button],
    'too many fields'=>array_map(fn ($i)=>field('a'.$i,'text'), range(1,33)),
];
foreach ($invalid as $name=>$case) {
    refuses($name, fn()=>Form::definition(wire($case)));
    $request['input']['content']['form'] = $case;
    refuses('send '.$name, fn()=>Contract::input(Operation::Send, wire($request)));
}

foreach ([
    'filter'=>['confirm'=>'false'],'hidden'=>['other'=>'stale'],'unknown'=>['unknown'=>'x'],
    'flag'=>['confirm'=>'1'],'number'=>['fee'=>'0.25'],'range'=>['fee'=>'4.1'],'notation'=>['fee'=>'1e0'],
    'date'=>['day'=>'2024-02-30'],'time'=>['start'=>'07:59'],'second'=>['start'=>'12:00:00'],
    'url'=>['site'=>'javascript:bad'],'credentials'=>['site'=>'https://a@example.test'],
    'email'=>['mail'=>'a@'],'phone'=>['phone'=>'+++'],'short'=>['name'=>'x'],'text'=>['name'=>"a\nb"],
    'empty'=>['note'=>" \n "],'control'=>['note'=>"a\u{2028}b"],'duplicate choice'=>['tags'=>['two','two']],
    'count'=>['tags'=>['one','two','three']],'translation'=>['tags'=>['Un']],
    'slider'=>['count'=>'3'],'files'=>['attachment'=>['bad']],'duplicate file'=>['attachment'=>[$file,$file]],
    'text list'=>['name'=>['abc','def']],'empty list'=>['tags'=>[]],
] as $name=>$replace) {
    refuses($name, fn()=>Form::render($form, answers($replace + $values)));
}
foreach (['confirm','site','note','attachment'] as $name) {
    refuses('missing '.$name, fn()=>Form::render($form, answers(array_diff_key($values, [$name=>true]))));
}
refuses('disabled', fn()=>Form::render($form, answers(['mail'=>'a@example.test']+$short)));
refuses('duplicate answer', fn()=>Form::render($form, [...answers($values), ...answers(['name'=>'Eve'])]));
refuses('reused file', fn()=>Form::render(wire([field('a','file'),field('b','file')]), answers(['a'=>$file,'b'=>$file])));
$long = wire([field('a','textarea')]);
check(strlen(Form::render($long, answers(['a'=>str_repeat('é',4093).'a']))) === 8192, '8 KiB accepted');
refuses('over 8 KiB', fn()=>Form::render($long, answers(['a'=>str_repeat('é',4094)])));
refuses('over 4096 characters', fn()=>Form::render($long, answers(['a'=>str_repeat('x',4097)])));

// Neither timing nor translated labels participate in matching an application request.
$dispatch = ['id'=>$file, 'revision'=>2, 'attempt_id'=>$other, 'message_id'=>$file,
    'contact_point_id'=>$other, 'instance'=>$other, 'channel'=>'web', 'operation'=>'messages.send', 'version'=>1,
    'submit_before'=>'2030-01-01T10:00:00Z', 'reply_context'=>['id'=>$other],
    'content'=>['type'=>'text','version'=>1,'text'=>$expected,'answers'=>answers($values)]];
$submit = static fn (array $body) => SubmissionRequest::fromDispatch(['request_id'=>$file,'result'=>$body],$file);
$ordinary = $submit($dispatch);
$dispatch['content']['timing'] = 'steer';
$guided = $submit($dispatch);
check($ordinary->guideAt === null && $guided->guideAt !== null && $ordinary->incomingPages() === $guided->incomingPages(),
    'Equivalent structured answer for ordinary and forced delivery');
$item = $guided->incomingPages()[0][0];
check($item['id'] === $file && $item['in_reply_to'] === $other && array_column($item['answers'],'values','id')
    === array_column(answers($values),'values','id'), 'Translated choices, comments and exact submitted values');
$wrong = $dispatch;
unset($wrong['reply_context']);
check($submit($wrong) === null && $submit(['reply_context'=>['id'=>$file]] + $dispatch) === null,
    'No unbound or self-referencing answers');
$wrong = $dispatch;
$wrong['content']['answers'][] = $wrong['content']['answers'][0];
check($submit($wrong) === null, 'No duplicate field at dispatch');
$wrong = $dispatch;
unset($wrong['content']['answers']);
check(!isset($submit($wrong)->incomingPages()[0][0]['answers']), 'Text-only guidance never manufactures answers');
$longAnswers = answers(['a'=>str_repeat('é',4093).'a']);
$dispatch['content']['answers'] = $longAnswers;
$dispatch['content']['text'] = Form::render($long,$longAnswers);
$pages = $submit($dispatch)->incomingPages();
check(count($pages) === 2 && $pages[0][0]['answers'] === $longAnswers && !isset($pages[1][0]['answers'])
    && $pages[0][0]['text'].$pages[1][0]['text'] === $dispatch['content']['text'], 'Complete answer once over paged text');

// Attachment bounds: exact byte limit, and at most four files per field.
$digest = hash('sha256', '');
$attach = fn (int $size) => new FormAttachment('a.log', 'text/plain', $digest, $size);
check($attach(FormAttachment::LIMIT)->size === 8388608, 'Exact size limit accepted');
refuses('over size limit', fn()=>$attach(FormAttachment::LIMIT + 1));
refuses('empty attachment', fn()=>$attach(0));
$files = array_map(fn (int $i) => substr($file, 0, -1).$i, range(1, 5));
$upload = wire([field('a','file')]);
Form::render($upload, answers(['a'=>array_slice($files, 0, 4)]));
refuses('five files', fn()=>Form::render($upload, answers(['a'=>$files])));
refuses('field maximum above four', fn()=>Form::definition(wire([field('a','file',['max'=>'5'])])));
$bounded = wire([field('a','file',['min'=>'2','max'=>'2'])]);
refuses('below file minimum', fn()=>Form::render($bounded, answers(['a'=>$files[0]])));
refuses('above file maximum', fn()=>Form::render($bounded, answers(['a'=>array_slice($files, 0, 3)])));

if (($argv[1] ?? '') === '--vectors') {
    echo json_encode(compact('valid','invalid') + ['schema'=>Form::schema()], JSON_THROW_ON_ERROR);
} else {
    echo "Form declarations, conditions, bounds, stable answers and legacy contracts passed.\n";
}
