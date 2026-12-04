<?php
declare(strict_types=1);
// Native desktop app: a task list. Both the widgets and the app are written in PHP syntax.

use Phpn\Ui\{App, VBox, HBox, Label, Button, TextInput, Checkbox, Divider, Spacer, Theme};

final class TaskList
{
    private array $tasks = [['Write the compiler', true], ['Add a GC', true], ['Desktop GUI', false]];
    private VBox $rows;
    private Label $status;
    private TextInput $input;

    public function __construct()
    {
        $this->rows = new VBox([], 6);
        $this->status = new Label('', 13, Theme::MUTED);
        $this->input = new TextInput('New task...', fn(string $t) => $this->add($t));
        $this->refresh();
    }

    public function add(string $text): void
    {
        $text = trim($text);
        if ($text === '') return;
        $this->tasks[] = [$text, false];
        $this->input->value = '';
        $this->refresh();
    }

    private function refresh(): void
    {
        $items = [];
        foreach ($this->tasks as $i => [$text, $done]) {
            $items[] = new HBox([
                (new Checkbox($text, $done, function (bool $v) use ($i) {
                    $this->tasks[$i][1] = $v;
                    $this->refresh();
                }))->grow(),
                new Button('×', function () use ($i) {
                    array_splice($this->tasks, $i, 1);
                    $this->refresh();
                }, 'ghost'),
            ], 8, 8, Theme::SURFACE, 10, Theme::BORDER);
        }
        $this->rows->items = $items;
        $doneCount = count(array_filter($this->tasks, fn($v) => $v[1]));
        $this->status->text = sprintf('%d tasks · %d done · %d left',
            count($this->tasks), $doneCount, count($this->tasks) - $doneCount);
    }

    public function ui(): VBox
    {
        return new VBox([
            new Label('Tasks', 26, Theme::TEXT, true),
            new Label('phpn · native desktop app (X11 + cairo)', 13, Theme::MUTED),
            new Spacer(4),
            new HBox([$this->input->grow(), new Button('Add', fn() => $this->add($this->input->value))], 8),
            new Divider(),
            $this->rows,
            new Spacer(2),
            $this->status,
        ], 10, 24);
    }
}

$app = new App('Tasks — phpn', 460, 520);
$app->run((new TaskList())->ui());
