<?php

namespace App\Filament\App\Resources\Instances\Pages;

use App\Filament\App\Resources\Instances\InstanceResource;
use App\Models\Instance;
use App\Services\Evolution\Exceptions\EvolutionException;
use App\Services\Instances\InstanceLimitReachedException;
use App\Services\Instances\InstanceManager;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ManageInstances extends ManageRecords
{
    protected static string $resource = InstanceResource::class;

    public function getSubheading(): ?string
    {
        $tenant = Auth::user()->tenant;

        return sprintf('%d de %d conexões do plano em uso.', app(InstanceManager::class)->activeCount(), $tenant->max_instances);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova conexão')
                ->using(function (array $data, CreateAction $action): Instance {
                    try {
                        return app(InstanceManager::class)->create(Auth::user()->tenant, $data['label'], (int) $data['department_id']);
                    } catch (InstanceLimitReachedException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    } catch (EvolutionException $e) {
                        Log::error('Instance creation failed', ['error' => $e->getMessage()]);
                        Notification::make()->title('Não foi possível criar a conexão')->body('O serviço de WhatsApp não respondeu. Tente novamente.')->danger()->send();
                    }

                    throw new Halt;
                })
                ->successNotificationTitle('Conexão criada. Clique em Conectar para ler o QR Code.'),
        ];
    }
}
