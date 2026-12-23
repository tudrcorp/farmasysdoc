<?php

namespace App\Filament\Resources\WhatsappConversationEvents\Tables;

use App\Enums\WhatsappConversationEventType;
use App\Filament\Resources\WhatsappConversations\WhatsappConversationResource;
use App\Models\User;
use App\Models\WhatsappConversationEvent;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class WhatsappConversationEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user:id,name', 'targetUser:id,name', 'conversation.contact']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateIcon(Heroicon::ClipboardDocumentList)
            ->emptyStateHeading('Sin movimientos registrados')
            ->emptyStateDescription('Aquí aparece cada caso que llega a la bandeja y lo que hizo cada analista con él.')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y h:i:s A')
                    ->description(fn (WhatsappConversationEvent $record): string => $record->created_at->diffForHumans())
                    ->sortable(),
                TextColumn::make('event')
                    ->label('Acción')
                    ->badge()
                    ->formatStateUsing(fn (WhatsappConversationEventType $state): string => $state->label())
                    ->color(fn (WhatsappConversationEventType $state): string => $state->color()),
                TextColumn::make('user.name')
                    ->label('Analista')
                    ->placeholder('Sistema')
                    ->description(fn (WhatsappConversationEvent $record): string => $record->sourceLabel())
                    ->searchable(),
                TextColumn::make('targetUser.name')
                    ->label('Para')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('conversation.contact.full_name')
                    ->label('Cliente')
                    ->state(fn (WhatsappConversationEvent $record): string => $record->conversation?->contact?->displayName() ?? 'Conversación #'.$record->whatsapp_conversation_id)
                    ->description(fn (WhatsappConversationEvent $record): string => 'Conversación #'.$record->whatsapp_conversation_id),
                TextColumn::make('reason')
                    ->label('Motivo / nota')
                    ->placeholder('—')
                    ->wrap()
                    ->limit(160)
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('user_id')
                    ->label('Analista')
                    ->searchable()
                    ->options(fn (): array => User::query()
                        ->whereIn('id', WhatsappConversationEvent::query()->whereNotNull('user_id')->distinct()->select('user_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                SelectFilter::make('event')
                    ->label('Acción')
                    ->multiple()
                    ->options(WhatsappConversationEventType::options()),
                SelectFilter::make('whatsapp_conversation_id')
                    ->label('Conversación')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => WhatsappConversationEvent::query()
                        ->select('whatsapp_conversation_id')
                        ->distinct()
                        ->whereHas('conversation.contact', function (Builder $contact) use ($search): void {
                            $digits = (string) preg_replace('/\D+/', '', $search);

                            $contact->where('full_name', 'like', '%'.$search.'%')
                                ->orWhere('profile_name', 'like', '%'.$search.'%')
                                ->when($digits !== '', fn (Builder $byDigits): Builder => $byDigits->orWhere('phone', 'like', '%'.$digits.'%'));
                        })
                        ->limit(30)
                        ->with('conversation.contact')
                        ->get()
                        ->mapWithKeys(fn (WhatsappConversationEvent $event): array => [$event->whatsapp_conversation_id => ($event->conversation?->contact?->displayName() ?? 'Cliente').' · #'.$event->whatsapp_conversation_id])
                        ->all())
                    ->getOptionLabelUsing(fn (mixed $value): string => 'Conversación #'.$value),
                Filter::make('created_at')
                    ->label('Fechas')
                    ->schema([
                        DatePicker::make('desde')->label('Desde'),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['desde'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '>=', Carbon::parse($date)->startOfDay()))
                        ->when($data['hasta'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '<=', Carbon::parse($date)->endOfDay())))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['desde'] ?? null) {
                            $indicators['desde'] = 'Desde '.Carbon::parse($data['desde'])->format('d/m/Y');
                        }

                        if ($data['hasta'] ?? null) {
                            $indicators['hasta'] = 'Hasta '.Carbon::parse($data['hasta'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->recordActions([
                Action::make('openConversation')
                    ->label('Ver conversación')
                    ->icon(Heroicon::ChatBubbleLeftRight)
                    ->color('gray')
                    ->visible(fn (): bool => WhatsappConversationResource::canViewAny())
                    ->url(fn (WhatsappConversationEvent $record): string => WhatsappConversationResource::getUrl('index', ['conversacion' => $record->whatsapp_conversation_id])),
            ]);
    }
}
