<?php

namespace App\Filament\Resources\LeadFields\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class LeadFieldForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('label')
                    ->label('Name')
                    ->helperText('Shown as the column name. It does not change what is sent or stored.')
                    ->required()
                    ->maxLength(255),
            ]);
    }
}
