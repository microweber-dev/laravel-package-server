<?php

namespace App\View\Columns;

use Illuminate\Database\Eloquent\Model;
use Rappasoft\LaravelLivewireTables\Exceptions\DataTableConfigurationException;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Columns\Traits\Configuration\BooleanColumnConfiguration;
use Rappasoft\LaravelLivewireTables\Views\Columns\Traits\Helpers\BooleanColumnHelpers;
use Rappasoft\LaravelLivewireTables\Views\Traits\Core\HasCallback;

class BooleanSwitchColumn extends Column
{
    use BooleanColumnConfiguration,
        BooleanColumnHelpers,
        HasCallback;

    protected string $type = 'icons';
    protected bool $successValue = true;
    protected string $view = 'livewire.tables.includes.columns.boolean_switch';
    protected bool $isToggleable = false;
    protected ?string $toggleMethod = null;

    protected array $options = [];

    public function options(array $options = [])
    {
        $this->options = $options;
        return $this;
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    public function getContents(Model $row): \Illuminate\Contracts\View\View|string|null
    {
        if ($this->isLabel()) {
            throw new DataTableConfigurationException('You can not specify a boolean column as a label.');
        }

        $value = $this->getValue($row);

        return view($this->getView())
            ->withColumn($this)
            ->withRow($row)
            ->withOptions($this->getOptions())
            ->withComponent($this->getComponent())
            ->withSuccessValue($this->getSuccessValue())
            ->withType($this->getType())
            ->withStatus($this->hasCallback() ? call_user_func($this->getCallback(), $value, $row) : (bool)$value === true);
    }
}
