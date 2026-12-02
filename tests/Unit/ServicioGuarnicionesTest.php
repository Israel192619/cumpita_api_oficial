<?php
namespace Tests\Unit;
use Tests\TestCase;
use App\Models\OrdenDetalle;
use App\Services\ServicioGuarnicionesService;
class ServicioGuarnicionesTest extends TestCase
{
    private function opcion(int $id, string $nombre, string $grupo = 'Guarniciones'): object { return (object) ['id'=>$id,'nombre'=>$nombre,'modificador'=>(object)['nombre'=>$grupo]]; }
    private function detalle(array $actuales, ?string $nombre = 'Normal'): OrdenDetalle {
        $papa=$this->opcion(1,'Papas fritas');$arroz=$this->opcion(2,'Arroz batido');
        $d=new OrdenDetalle();
        $d->setRelation('combinacion',$nombre ? (object)['nombre'=>$nombre,'opciones'=>collect([$papa,$arroz])] : null);
        $d->setRelation('opciones',collect($actuales)->map(fn($o)=>(object)['modificadorOpcion'=>$o]));
        return $d;
    }
    public function test_normal_y_alternativo_mantienen_las_presas_y_sus_cantidades(): void {
        $actuales=[$this->opcion(1,'Papas fritas'),$this->opcion(2,'Arroz batido'),$this->opcion(3,'Entre pierna','Presas'),$this->opcion(3,'Entre pierna','Presas')];
        foreach(['Normal','Alternativo','Alternativa']as $nombre)$this->assertSame([$nombre,'Entre pierna ×2'],(new ServicioGuarnicionesService)->resumir($this->detalle($actuales,$nombre)));
    }
    public function test_personalizado_muestra_guarniciones_reales_y_presas(): void {
        $actuales=[$this->opcion(1,'Papas fritas'),$this->opcion(4,'Yuca'),$this->opcion(3,'Ala','Presas')];
        $this->assertSame(['Papas fritas','Yuca','Ala'],(new ServicioGuarnicionesService)->resumir($this->detalle($actuales)));
    }
    public function test_sin_combinacion_no_inventa_un_nombre_y_conserva_otras_opciones(): void {
        $this->assertSame(['Yuca','Bien cocido'],(new ServicioGuarnicionesService)->resumir($this->detalle([$this->opcion(4,'Yuca'),$this->opcion(8,'Bien cocido','Término')],null)));
    }
}
