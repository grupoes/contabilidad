<?php

namespace App\Controllers;

use App\Models\AmorPagosServiciosModel;
use App\Models\ContribuyenteModel;
use App\Models\SistemaModel;
use App\Models\MetodoPagoModel;
use App\Models\MovimientoModel;
use App\Models\ServidorModel;
use App\Models\PagoServidorModel;
use App\Models\PagoAnualModel;
use App\Models\PagoAmoAnualModel;
use App\Models\AmortizacionPagoAnualModel;
use App\Models\ServicioModel;
use App\Models\ServicioPagosModel;

class Cobros extends BaseController
{
    public function index()
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $menu = $this->permisos_menu();

        return view('cobros/servidor', compact('menu'));
    }

    public function renderContribuyentes($servicio, $estado)
    {
        $contribuyentes = $this->renderContribuyentesDeuda($servicio, $estado);

        return $this->response->setJSON($contribuyentes);
    }


    public function cobrarView($id)
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $contri = new ContribuyenteModel();

        $datos = $contri->find($id);

        $metodo = new MetodoPagoModel();
        $metodos = $metodo->where('estado', 1)->findAll();

        $menu = $this->permisos_menu();

        return view('cobros/cobrarServidor', compact('id', 'datos', 'menu', 'metodos'));
    }

    public function verificarSiTieneCronograma($id)
    {
        $servidor = new ServidorModel();

        $cronograma = $servidor->where('contribuyente_id', $id)->first();

        if (!$cronograma) {
            return $this->response->setJSON(['status' => false]);
        }

        return $this->response->setJSON(['status' => true]);
    }

    public function renderMontos($id)
    {
        $servidor = new ServidorModel();

        $monto = $servidor->select("DATE_FORMAT(fecha_inicio, '%d-%m-%Y') as fecha_inicio, monto")->where('contribuyente_id', $id)->orderBy('id', 'desc')->findAll();

        return $this->response->setJSON($monto);
    }

    public function addMonto()
    {
        $servidor = new ServidorModel();
        $pagoServidor = new PagoServidorModel();

        $servidor->db->transStart();

        try {

            $data = $this->request->getPost();

            $id_contribuyente = $data['id_empresa'] ?? null;
            $monto = $data['addMonto'] ?? null;
            $fecha = $data['primeraFecha'] ?? null;

            if (!$id_contribuyente || !is_numeric($id_contribuyente)) {
                throw new \Exception("Contribuyente no válido.");
            }

            if (!is_numeric($monto) || (float) $monto <= 0) {
                throw new \Exception("Ingrese un monto mayor a 0.");
            }

            $d = \DateTime::createFromFormat('Y-m-d', (string) $fecha);
            if (!$d || $d->format('Y-m-d') !== $fecha) {
                throw new \Exception("Ingrese una fecha válida.");
            }

            $montosActivos = $servidor->where('contribuyente_id', $id_contribuyente)->where('estado', 1)->findAll();

            if (!empty($montosActivos)) {
                // Cambio de monto: cierra el monto vigente y registra el nuevo, sin generar periodos de pago
                foreach ($montosActivos as $anterior) {
                    if ($fecha <= $anterior['fecha_inicio']) {
                        throw new \Exception("La fecha debe ser posterior al inicio del monto vigente (" . $anterior['fecha_inicio'] . ").");
                    }
                }

                $fecha_cierre = date('Y-m-d', strtotime($fecha . ' -1 day'));

                foreach ($montosActivos as $anterior) {
                    $servidor->update($anterior['id'], ['fecha_fin' => $fecha_cierre, 'estado' => 0]);
                }

                $servidor->insert([
                    'contribuyente_id' => $id_contribuyente,
                    'monto' => $monto,
                    'fecha_inicio' => $fecha,
                    'fecha_fin' => '',
                    'estado' => 1
                ]);

                $servidor->db->transComplete();

                if ($servidor->db->transStatus() === false) {
                    throw new \Exception("Error al realizar la operación.");
                }

                return $this->response->setJSON(['status' => 'success', 'message' => "Monto actualizado correctamente"]);
            }

            $fecha_actual = date('Y-m-d');

            $datos_servidor = [
                'contribuyente_id' => $id_contribuyente,
                'monto' => $monto,
                'fecha_inicio' => $fecha,
                'fecha_fin' => '',
                'estado' => 1
            ];

            $servidor->insert($datos_servidor);

            if ($fecha >= $fecha_actual) {
                $fecha_inicio = $fecha;
                $fecha_fin = $this->sumFechaAnioServidor($fecha_inicio);

                $datos_pago_servidor = [
                    'contribuyente_id' => $id_contribuyente,
                    'monto_total' => $monto,
                    'fecha_inicio' => $fecha_inicio,
                    'fecha_fin' => $fecha_fin,
                    'monto_pagado' => 0,
                    'monto_pendiente' => $monto,
                    'estado' => 'pendiente',
                    'usuario_id_cobra' => session()->id,
                ];

                $pagoServidor->insert($datos_pago_servidor);
            } else {
                $fecha_seguimiento = $fecha;

                while ($fecha < $fecha_actual) {

                    $fecha_inicio = $fecha_seguimiento;
                    $fecha_fin = $this->sumFechaAnioServidor($fecha_inicio);

                    $datos_pago_servidor = [
                        'contribuyente_id' => $id_contribuyente,
                        'monto_total' => $monto,
                        'fecha_inicio' => $fecha_inicio,
                        'fecha_fin' => $fecha_fin,
                        'monto_pagado' => 0,
                        'monto_pendiente' => $monto,
                        'estado' => 'pendiente',
                        'usuario_id_cobra' => session()->id,
                    ];

                    $pagoServidor->insert($datos_pago_servidor);

                    $fecha_seguimiento = $this->sumFechaAnio($fecha_inicio);
                    $fecha = $fecha_fin;
                }
            }

            $servidor->db->transComplete();

            if ($servidor->db->transStatus() === false) {
                throw new \Exception("Error al realizar la operación.");
            }

            return $this->response->setJSON(['status' => 'success', 'message' => "Monto agregado correctamente"]);
        } catch (\Exception $e) {
            $servidor->db->transRollback();
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function renderPagosServidor($id)
    {
        $pagoServidor = new PagoServidorModel();

        $pagos = $pagoServidor->select("id, DATE_FORMAT(fecha_inicio, '%d-%m-%Y') as fecha_inicio, DATE_FORMAT(fecha_fin, '%d-%m-%Y') as fecha_fin, DATE_FORMAT(fecha_pago, '%d-%m-%Y') as fecha_pago, DATE_FORMAT(fecha_proceso, '%d-%m-%Y') as fecha_proceso, monto_total, monto_pagado, monto_pendiente, usuario_id_cobra, estado, numero_notas, url_pdf_nota")->where('contribuyente_id', $id)->where('estado !=', 'eliminado')->orderBy('id', 'desc')->findAll();

        return $this->response->setJSON($pagos);
    }

    public function renderContribuyentesDeudaAll()
    {
        $data = $this->countAllServidorDeuda();
        return $this->response->setJSON($data);
    }

    public function getCobrosAnuales($tipo, $estado)
    {
        $contribuyente = new ContribuyenteModel();

        $cobrar = $this->getPermisosAcciones(13, session()->perfil_id, 'cobrar anual');

        $tipo_servicio = "";

        if ($tipo !== "TODOS") {
            $tipo_servicio = " AND tipoServicio = '$tipo' ";
        }

        $contribuyentes = $contribuyente->query("SELECT c.id, c.ruc, c.razon_social, (SELECT COUNT(*) FROM pago_anual p WHERE p.contribuyente_id = c.id AND p.estado = 'Pendiente') AS pagos_pendientes FROM contribuyentes c INNER JOIN configuracion_notificacion cn ON cn.ruc_empresa_numero = c.ruc where cn.id_tributo IN (11, 12, 13, 14) and c.estado = $estado $tipo_servicio GROUP BY c.id, c.ruc, c.razon_social ORDER BY pagos_pendientes DESC")->getResultArray();

        foreach ($contribuyentes as $key => $value) {
            $cobrarAnual = "";

            if ($cobrar) {
                $cobrarAnual = "<a href='" . base_url() . "cobrar-anual/" . $value['id'] . "' class='btn btn-success'> COBRAR</a>";
            }

            $contribuyentes[$key]['cobrar'] = $cobrarAnual;
        }

        return $this->response->setJSON($contribuyentes);
    }

    public function cobrarAnualView($id)
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $contri = new ContribuyenteModel();

        $datos = $contri->find($id);

        $metodo = new MetodoPagoModel();
        $metodos = $metodo->where('estado', 1)->findAll();

        $menu = $this->permisos_menu();

        return view('cobros/cobrarAnual', compact('id', 'datos', 'menu', 'metodos'));
    }

    public function renderPagosAnual($id)
    {
        $pagoAnual = new PagoAnualModel();

        $pagos = $pagoAnual->select("pago_anual.id, pago_anual.anio_correspondiente, DATE_FORMAT(pago_anual.fecha_pago, '%d-%m-%Y') as fecha_pago, DATE_FORMAT(pago_anual.fecha_proceso, '%d-%m-%Y') as fecha_proceso, pago_anual.monto_total, pago_anual.monto_pagado, pago_anual.monto_pendiente, pago_anual.usuario_id_cobra, pago_anual.estado, pdt_anual.link_pdf")->join('pdt_anual', 'pdt_anual.id_pdt_anual = pago_anual.pdt_anual_id')->where('pago_anual.contribuyente_id', $id)->where('pago_anual.estado !=', 'eliminado')->orderBy('pago_anual.id', 'desc')->findAll();

        return $this->response->setJSON($pagos);
    }

    public function montoAnual($id)
    {
        $pagoAnual = new PagoAnualModel();

        $monto = $pagoAnual->where('estado', 'Pendiente')->where('contribuyente_id', $id)->orderBy('id', 'ASC')->first();

        if ($monto) {
            $datos = array(
                "status" => "success",
                "monto" => $monto['monto_pendiente'],
            );
            return $this->response->setJSON($datos);
        } else {
            $datos = array(
                "status" => "error",
                "monto" => 0,
            );
            return $this->response->setJSON($datos);
        }
    }

    public function pagarAnual()
    {
        $pagoAnual = new PagoAnualModel();
        $contrib = new ContribuyenteModel();
        $paAmor = new PagoAmoAnualModel();
        $detalle = new AmortizacionPagoAnualModel();

        $pagoAnual->db->transBegin();

        try {

            $idContribuyente = $this->request->getvar('idcontribuyente');
            $metodoPago = $this->request->getvar('metodoPago');
            $monto = $this->request->getvar('monto');
            $fecha_proceso = $this->request->getvar('fecha_proceso');

            $dataContrib = $contrib->where('id', $idContribuyente)->first();

            $nameFile = "";

            if ($metodoPago != 1) {
                $voucher = $this->request->getFile('voucher');

                if ($voucher->isValid() && !$voucher->hasMoved()) {
                    $newName = $voucher->getRandomName();
                    $voucher->move(FCPATH . 'vouchers', $newName);

                    $nameFile = $newName;
                }

                $id_sede = "";
            } else {
                $id_sede = $this->request->getvar('selectSede');
            }

            $idPagoAmor = 0;

            $dataSede = $this->Aperturar($metodoPago, $id_sede);

            if ($metodoPago == 1) {
                $sesionId = $dataSede['idSesionFisica'];

                $iduser = $dataSede['idUser'];
            } else {
                $sesionId = $dataSede['idSesionVirtual'];
                +$iduser = session()->id;
            }

            $descripcion = "Pago Anual de " . $dataContrib['razon_social'];

            $idMovimiento = $this->generarMovimiento($sesionId, 1, 1, $metodoPago, $monto, $descripcion, 5, 'TICKET - 0001', 1, $fecha_proceso, $nameFile, $iduser);

            $data_honorario = array(
                "contribuyente_id" => $idContribuyente,
                "movimientoId" => $idMovimiento,
                "registro" => date('Y-m-d H:i:s'),
                "fecha" => date('Y-m-d'),
                "fecha_pago" => $fecha_proceso,
                "metodo_pago_id" => $metodoPago,
                "monto" => $monto,
                "vaucher" => $nameFile,
                "estado" => 1
            );

            $paAmor->insert($data_honorario);

            $idPagoAmor = $paAmor->getInsertID();

            $this->insertPagosAnuales($idPagoAmor, $monto, $idContribuyente, $fecha_proceso);

            if ($pagoAnual->db->transStatus() === false) {
                $pagoAnual->db->transRollback();
                throw new \Exception("Error al realizar la operación.");
            }

            $pagoAnual->db->transCommit();

            return $this->response->setJSON([
                "status" => "success",
                "message" => "Se guardo correctamente el pago"
            ]);
        } catch (\Exception $e) {
            $pagoAnual->db->transRollback();
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function insertPagosAnuales($idPagoAmor, $monto, $idContribuyente, $fecha_proceso)
    {
        $pagoAnual = new PagoAnualModel();
        $detalle = new AmortizacionPagoAnualModel();

        $getPendientes = $pagoAnual->select('SUM(monto_pendiente) as pendientes')->where('estado', 'Pendiente')->where('contribuyente_id', $idContribuyente)->first();

        $pendientes = $getPendientes['pendientes'];

        if ($pendientes == 0) {
            return $this->response->setJSON([
                "status" => "warning",
                "message" => "No hay pagos pendientes para este contribuyente",
            ]);
        }

        if ($monto > $pendientes) {
            return $this->response->setJSON([
                "status" => "warning",
                "message" => "El monto a pagar es mayor al monto pendiente",
            ]);
        }

        $data_pendientes = $pagoAnual->where('estado', 'Pendiente')->where('contribuyente_id', $idContribuyente)->orderBy('id', 'asc')->findAll();

        $i = 0;

        while ($monto > 0) {
            $id = $data_pendientes[$i]['id'];
            $monto_pendiente = $data_pendientes[$i]['monto_pendiente'];
            $monto_pagado = $data_pendientes[$i]['monto_pagado'];

            if ($monto_pendiente <= $monto) {
                $monto_pagado = $monto_pagado + $monto_pendiente;

                $pagoAnual->update($id, [
                    "fecha_pago" => date('Y-m-d H:i:s'),
                    "fecha_proceso" => $fecha_proceso,
                    "monto_pendiente" => 0.00,
                    "monto_pagado" => $monto_pagado,
                    "estado" => "pagado",
                ]);

                $datosPagos = array(
                    "pago_anual_id" => $id,
                    "amop_id" => $idPagoAmor,
                    "monto" => $monto,
                );

                $detalle->insert($datosPagos);

                $monto = $monto - $monto_pendiente;
            } else {
                $monto_pendiente = $monto_pendiente - $monto;

                $monto_pagado = $monto_pagado + $monto;

                $pagoAnual->update($id, [
                    "fecha_pago" => date('Y-m-d H:i:s'),
                    "fecha_proceso" => $fecha_proceso,
                    "monto_pendiente" => $monto_pendiente,
                    "monto_pagado" => $monto_pagado,
                    "estado" => "Pendiente",
                ]);

                $datosPagos = array(
                    "pago_anual_id" => $id,
                    "amop_id" => $idPagoAmor,
                    "monto" => $monto,
                );

                $detalle->insert($datosPagos);

                $monto = 0;
            }

            $i++;
        }
    }

    public function renderAmortizacionAnual($id)
    {
        $paAmor = new PagoAmoAnualModel();
        $detalle = new AmortizacionPagoAnualModel();

        $paAmor->query("SET lc_time_names = 'es_ES'");

        $pagos = $paAmor->query("SELECT p.id, p.contribuyente_id, DATE_FORMAT(p.fecha_pago , '%d-%m-%Y') as fecha_pago, DATE_FORMAT(p.registro, '%d-%m-%Y %H-%i-%s') as registro, p.fecha, p.monto, p.estado, p.vaucher, mp.metodo from amo_pagos_anual p INNER JOIN metodos_pagos mp ON mp.id = p.metodo_pago_id where p.contribuyente_id = $id and p.estado = 1 order by p.id desc")->getResult();

        foreach ($pagos as $key => $value) {
            $id = $value->id;

            $detalle_pagos = $detalle->query("SELECT pa.monto, p.anio_correspondiente FROM amortizacion_pago_anual as pa INNER JOIN pago_anual as p ON p.id = pa.pago_anual_id WHERE pa.amop_id = $id")->getResult();

            $pagos[$key]->pagos = $detalle_pagos;
        }

        return $this->response->setJSON($pagos);
    }

    public function getPagoAnual($id)
    {
        $pago = new PagoAmoAnualModel();

        $data = $pago->find($id);

        return $this->response->setJSON($data);
    }

    public function deletePagoAnual($id)
    {
        $pagoHo = new PagoAmoAnualModel();
        $mov = new MovimientoModel();
        $detalle = new AmortizacionPagoAnualModel();

        $pagoHo->db->transStart();

        try {
            $data = $pagoHo->find($id);

            $contribId = $data['contribuyente_id'];
            $monto = $data['monto'];
            $moviId = $data['movimientoId'];

            $mov->update($moviId, ['mov_estado' => 0]);

            $pagoHo->update($id, ['estado' => 0]);

            $detalle->where('amop_id', $id)->delete();

            $this->deletePagosAnuales($contribId, $monto);

            $pagoHo->db->transComplete();

            if ($pagoHo->db->transStatus() === false) {
                throw new \Exception("Error al realizar la operación.");
            }

            return $this->response->setJSON([
                "status" => "success",
                "message" => "Se elimino correctamente"
            ]);
        } catch (\Exception $e) {
            $pagoHo->db->transRollback();

            return $this->response->setJSON([
                "status" => "error",
                "message" => $e->getMessage()
            ]);
        }
    }

    public function deletePagosAnuales($contribId, $monto)
    {
        $pago = new PagoAnualModel();

        $dataPago = $pago->where('contribuyente_id', $contribId)->where('estado !=', 'eliminado')->orderBy('id', 'DESC')->findAll();

        $montoRestante = $monto;

        foreach ($dataPago as $key => $value) {
            if ($montoRestante <= 0) {
                break;
            }

            $montoPagado = $value['monto_pagado'];
            $montoTotal = $value['monto_total'];

            if ($montoRestante >= $montoPagado) {
                $pago->update($value['id'], ['estado' => 'eliminado']);
                $montoRestante -= $montoPagado;
            } else {
                $nuevoMontoPagado = $montoPagado - $montoRestante;
                $nuevoMontoPendiente = $montoTotal - $nuevoMontoPagado;

                $pago->update($value['id'], [
                    'monto_pagado' => $nuevoMontoPagado,
                    'monto_pendiente' => $nuevoMontoPendiente,
                    'estado' => 'pendiente'
                ]);

                $montoRestante = 0;
            }
        }
    }

    public function updatePagoAnual()
    {
        $paAmor = new PagoAmoAnualModel();
        $detalle = new AmortizacionPagoAnualModel();
        $mov = new MovimientoModel();

        try {
            $detalle->db->transBegin();

            $id = $this->request->getVar('id_Pago');
            $monto = $this->request->getVar('monto_mov');
            $datePago = $this->request->getVar('datePago');
            $metodo_pago = $this->request->getVar('metodo_pago');
            $montoActual = $this->request->getVar('montoActual');

            $dataPago = $paAmor->find($id);

            $contribId = $dataPago['contribuyente_id'];

            $montoOriginal = $monto;

            $detalle->where('amop_id', $id)->delete();

            $this->deletePagosAnuales($contribId, $montoActual);

            $this->insertPagosAnuales($id, $monto, $contribId, $datePago);

            $dataPagoHono = [
                "monto" => $montoOriginal,
                "fecha_pago" => $datePago,
                "metodo_pago_id" => $metodo_pago
            ];

            $paAmor->update($id, $dataPagoHono);

            $movId = $dataPago['movimientoId'];

            $dataMov = [
                "mov_monto" => $montoOriginal,
                "mov_fecha_pago" => $datePago,
                "id_metodo_pago" => $metodo_pago
            ];

            $mov->update($movId, $dataMov);

            if ($detalle->db->transStatus() === false) {
                $detalle->db->transRollback();
                throw new \Exception("Error al realizar la operación.");
            }

            $detalle->db->transCommit();

            return $this->response->setJSON([
                "status" => "success",
                "message" => "Se guardo correctamente"
            ]);
        } catch (\Exception $e) {
            $detalle->db->transRollback();
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function updateVaucherAnual()
    {
        $pago = new PagoAmoAnualModel();

        try {
            $idPago = $this->request->getVar('idPago');
            $voucher = $this->request->getFile('imagenVoucher');

            $dataPago = $pago->find($idPago);

            $nameFileDelete = $dataPago['vaucher'];

            $filePath = FCPATH . 'pagoAnual/' . $nameFileDelete;

            if (file_exists($filePath)) {
                unlink($filePath);
            }

            $nameFile = "";

            if ($voucher->isValid() && !$voucher->hasMoved()) {
                $newName = $voucher->getRandomName();
                $voucher->move(FCPATH . 'pagoAnual', $newName);

                $nameFile = $newName;
            }

            $data = [
                "vaucher" => $nameFile
            ];

            $pago->update($idPago, $data);

            return $this->response->setJSON([
                "status" => "success",
                "message" => "Se guardo correctamente"
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function deleteAmortizationService($id)
    {
        $amorPago = new AmorPagosServiciosModel();
        $serviceModel = new ServicioModel();
        $movModel = new MovimientoModel();

        $amorPago->db->transStart();

        try {
            $dataAmor = $amorPago->find($id);

            if (!$dataAmor) {
                throw new \Exception("No se encontró la amortización.");
            }

            // Validar que sea la última (consecutiva)
            $ultima = $amorPago->where('servicio_id', $dataAmor['servicio_id'])
                ->where('estado', 1)
                ->orderBy('id', 'DESC')
                ->first();

            if (!$ultima || $ultima['id'] != $id) {
                throw new \Exception("Solo se puede eliminar la última amortización realizada.");
            }

            $serviceId = $dataAmor['servicio_id'];
            $monto = $dataAmor['monto'];
            $movimientoId = $dataAmor['movimientoId'];

            // Desactivar movimiento
            $movModel->update($movimientoId, ['mov_estado' => 0]);

            // Desactivar amortización
            $amorPago->update($id, ['estado' => 0]);

            // Restaurar cuotas
            $this->restaurarCuotasServicio($serviceId, $monto);

            // Si el servicio estaba pagado o pendiente, recalcular el estado total no está mal
            $serviceModel->update($serviceId, ['estado' => 'pendiente']);

            $amorPago->db->transComplete();

            if ($amorPago->db->transStatus() === false) {
                throw new \Exception("Error al realizar la operación.");
            }

            return $this->response->setJSON(['status' => 'success', 'message' => 'Amortización eliminada correctamente.']);
        } catch (\Exception $e) {
            $amorPago->db->transRollback();
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    private function restaurarCuotasServicio($serviceId, $monto)
    {
        $pagosModel = new ServicioPagosModel();

        // Buscar las cuotas que tienen monto pagado, empezando por la ÚLTIMA pagada
        $pagadas = $pagosModel->where('servicio_id', $serviceId)
            ->where('monto_pagado >', 0)
            ->orderBy('fecha_programacion', 'DESC')
            ->orderBy('id', 'DESC')
            ->findAll();

        $montoRestante = $monto;

        foreach ($pagadas as $pago) {
            if ($montoRestante <= 0) break;

            $montoPagadoActual = $pago['monto_pagado'];
            $montoOriginal = $pago['monto'];

            if ($montoRestante >= $montoPagadoActual) {
                // Se resta todo lo pagado en esta cuota
                $pagosModel->update($pago['id'], [
                    'monto_pagado' => 0.00,
                    'monto_pendiente' => $montoOriginal,
                    'estado' => 'pendiente',
                    'fecha_pago' => null,
                    'fecha_proceso' => null,
                    'user_edit' => session()->id
                ]);
                $montoRestante -= $montoPagadoActual;
            } else {
                // Se resta solo una parte
                $nuevoMontoPagado = $montoPagadoActual - $montoRestante;
                $pagosModel->update($pago['id'], [
                    'monto_pagado' => $nuevoMontoPagado,
                    'monto_pendiente' => $montoOriginal - $nuevoMontoPagado,
                    'estado' => 'pendiente',
                    'user_edit' => session()->id
                ]);
                $montoRestante = 0;
            }
        }
    }

    public function updateVoucherService()
    {
        $pago = new AmorPagosServiciosModel();
        $movModel = new MovimientoModel();

        try {
            $idAmor = $this->request->getVar('idAmor');
            $metodo_id = $this->request->getVar('metodo_pago_id');
            $voucher = $this->request->getFile('vaucher_nuevo');

            if (!$idAmor) {
                throw new \Exception("ID de amortización no especificado.");
            }

            $dataAmor = $pago->find($idAmor);

            if (!$dataAmor) {
                throw new \Exception("Amortización no encontrada.");
            }

            $updateDataAmor = [];
            if ($metodo_id) {
                $updateDataAmor['metodo_pago_id'] = $metodo_id;
            }

            $nameFileDelete = $dataAmor['vaucher'];
            $nameFile = "";

            if ($voucher && $voucher->isValid() && !$voucher->hasMoved()) {
                $newName = $voucher->getRandomName();
                $voucher->move(FCPATH . 'vouchers', $newName);
                $nameFile = $newName;
                $updateDataAmor['vaucher'] = $nameFile;
            }

            // Actualizar Amortización
            if (!empty($updateDataAmor)) {
                $pago->update($idAmor, $updateDataAmor);
            }

            // Actualizar Movimiento
            if ($dataAmor['movimientoId']) {
                $updateDataMov = [];
                if ($metodo_id) {
                    $updateDataMov['id_metodo_pago'] = $metodo_id;
                }
                if ($nameFile) {
                    $updateDataMov['vaucher'] = $nameFile;
                }

                if (!empty($updateDataMov)) {
                    $movModel->update($dataAmor['movimientoId'], $updateDataMov);
                }
            }

            // Borrar anterior comprobante si se subió uno nuevo
            if ($nameFile && $nameFileDelete) {
                $filePath = FCPATH . 'vouchers/' . $nameFileDelete;
                if (file_exists($filePath)) {
                    @unlink($filePath);
                }
            }

            return $this->response->setJSON([
                "status" => "success",
                "message" => "Información actualizada correctamente"
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function cobroPlanificador()
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $menu = $this->permisos_menu();

        return view('cobros/planificador', compact('menu'));
    }

    public function createCobroServicio()
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $menu = $this->permisos_menu();


        $metodo = new MetodoPagoModel();
        $metodos = $metodo->where('estado', 1)->findAll();

        return view('cobros/newService', compact('menu', 'metodos'));
    }

    public function saveService()
    {
        $service = new ServicioModel();
        $pagos = new ServicioPagosModel();
        $amorPago = new AmorPagosServiciosModel();

        $service->db->transStart();

        try {
            $data = $this->request->getPost();
            $estado = $data['estado'];
            $monto = $data['monto'];
            $montos = $data['montos'];

            if ($estado === 'pendiente') {
                $comprobante = 3;

                $total = array_sum($montos);
                if ($total != $monto) {
                    return $this->response->setJSON(['status' => 'error', 'message' => 'El monto total de la programación no coincide con el monto del servicio']);
                }

                $hoy = new \DateTime('today');

                $hayAnteriores = false;
                $fechas = $data['fecha_programacion'];

                foreach ($fechas as $fecha) {
                    $f = new \DateTime($fecha);

                    if ($f < $hoy) {
                        $hayAnteriores = true;
                        break;
                    }
                }

                if ($hayAnteriores) {
                    return $this->response->setJSON(['status' => 'error', 'message' => 'No se pueden agregar fechas de programación anteriores a la fecha actual si el estado es pendiente']);
                }
            } else {
                $comprobante = $data['comprobante'];
                $metodos = $data['metodo_pago'];
                $total = array_sum($montos);
                if ($total != $monto) {
                    return $this->response->setJSON(['status' => 'error', 'message' => 'El monto total de los métodos de pago no coincide con el monto del servicio']);
                }

                if (count($metodos) !== count(array_unique($metodos))) {
                    return $this->response->setJSON(['status' => 'error', 'message' => 'No se pueden repetir metodos de pago si el estado es pagado']);
                }
            }

            $datos = [
                "comprobante_id" => $comprobante,
                "ruc" => $data['numeroDocumento'],
                "razon_social" => $data['razon_social'],
                "monto" => $data['monto'],
                "estado" => $data['estado'],
                "descripcion" => $data['description_service'],
                "url_pdf" => "",
                "url_ticket" => "",
                "user_add" => session()->id,
            ];

            $service->insert($datos);

            $serviceId = $service->getInsertID();

            if ($estado === 'pendiente') {
                $fechas = $data['fecha_programacion'];

                for ($i = 0; $i < count($montos); $i++) {
                    $datosPago = [
                        "servicio_id" => $serviceId,
                        "monto" => $montos[$i],
                        "fecha_programacion" => $fechas[$i],
                        "monto_pagado" => "0.00",
                        "monto_pendiente" => $montos[$i],
                        "estado" => 'pendiente',
                        "user_add" => session()->id
                    ];

                    $pagos->insert($datosPago);
                }
            } else {
                $metodos = $data['metodo_pago'];

                $datosPago = [
                    "servicio_id" => $serviceId,
                    "monto" => $monto,
                    "fecha_pago" => date('Y-m-d H:i:s'),
                    "fecha_proceso" => date('Y-m-d'),
                    "fecha_programacion" => date('Y-m-d'),
                    "monto_pagado" => $monto,
                    "monto_pendiente" => "0.00",
                    "estado" => 'pagado',
                    "user_add" => session()->id
                ];

                $pagos->insert($datosPago);

                $vaucher = $this->request->getFileMultiple('vaucher');

                for ($i = 0; $i < count($montos); $i++) {

                    $dataSede = $this->Aperturar($metodos[$i], session()->sede_id);

                    if ($metodos[$i] == 1) {
                        $sesionId = $dataSede['idSesionFisica'];
                        $nameFile = "";
                    } else {
                        $sesionId = $dataSede['idSesionVirtual'];

                        if ($vaucher[$i]->isValid() && !$vaucher[$i]->hasMoved()) {
                            $newName = $vaucher[$i]->getRandomName();
                            $vaucher[$i]->move(FCPATH . 'vouchers', $newName);

                            $nameFile = $newName;
                        } else {
                            $nameFile = "";
                        }
                    }

                    $idMovimiento = $this->generarMovimiento($sesionId, 1, 1, $metodos[$i], $monto, $data['description_service'], 5, 'TICKET - 0001', 1, date('Y-m-d'), $nameFile, session()->id);

                    $datosAmor = [
                        "servicio_id" => $serviceId,
                        "movimientoId" => $idMovimiento,
                        "registro" => $montos[$i],
                        "fecha_pago" => date('Y-m-d H:i:s'),
                        "metodo_pago_id" => $metodos[$i],
                        "monto" => $montos[$i],
                        "vaucher" => $nameFile,
                        "estado" => 1,
                        "user_add" => session()->id
                    ];

                    $amorPago->insert($datosAmor);
                }
            }

            $service->db->transComplete();

            if ($service->db->transStatus() === false) {
                throw new \Exception("Error al realizar la operación.");
            }

            return $this->response->setJSON(['status' => 'success', 'message' => 'Se guardo correctamente']);
        } catch (\Exception $e) {
            $service->db->transRollback();
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function allServices()
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $services = new ServicioModel();

        $data = $services->where('estado !=', 'eliminado')->orderBy('id', 'desc')->findAll();

        return $this->response->setJSON($data);
    }

    public function renderDeudoresAnualesAll()
    {
        $data = $this->renderDeudoresAnuales();

        return $this->response->setJSON($data);
    }

    public function serviceDetails($id)
    {
        if (!session()->logged_in) {
            return redirect()->to(base_url());
        }

        $serviceModel = new ServicioModel();
        $pagosModel = new ServicioPagosModel();
        $amorModel = new AmorPagosServiciosModel();
        $metodoModel = new MetodoPagoModel();

        $service = $serviceModel->find($id);

        if (!$service) {
            return redirect()->to(base_url('servicio'));
        }

        $pagos = $pagosModel->where('servicio_id', $id)->orderBy('fecha_programacion', 'ASC')->findAll();
        $amortizaciones = $amorModel->select('amor_pagos_servicios.*, metodos_pagos.metodo as metodo_nombre')
            ->join('metodos_pagos', 'metodos_pagos.id = amor_pagos_servicios.metodo_pago_id')
            ->where('servicio_id', $id)
            ->where('amor_pagos_servicios.estado', 1)
            ->orderBy('amor_pagos_servicios.id', 'DESC')
            ->findAll();

        $sedeModel = new \App\Models\SedeModel();

        $metodos = $metodoModel->where('estado', 1)->findAll();
        $sedes = $sedeModel->where('estado', 1)->findAll();
        $menu = $this->permisos_menu();

        return view('cobros/detalle_servicio', compact('menu', 'metodos', 'sedes', 'service', 'pagos', 'amortizaciones'));
    }

    public function saveAmortization()
    {
        $service = new ServicioModel();
        $amorPago = new AmorPagosServiciosModel();

        $service->db->transStart();

        try {
            $data = $this->request->getPost();
            $serviceId = $data['service_id'];
            $metodoPago = $data['metodo_pago_id'];
            $monto = $data['monto'];
            $fecha_proceso = $data['fecha_pago'];

            $serviceData = $service->find($serviceId);

            if ($serviceData['estado'] === 'pagado') {
                return $this->response->setJSON(['status' => 'error', 'message' => 'El servicio ya se encuentra pagado']);
            }

            $nameFile = "";

            if ($metodoPago != 1) {
                $voucher = $this->request->getFile('vaucher');

                if ($voucher && $voucher->isValid() && !$voucher->hasMoved()) {
                    $newName = $voucher->getRandomName();
                    $voucher->move(FCPATH . 'vouchers', $newName);
                    $nameFile = $newName;
                }
            }

            $sedeIdSelect = $data['sede_id'] ?? session()->sede_id;
            $dataSede = $this->Aperturar($metodoPago, $sedeIdSelect);

            if ($metodoPago == 1) {
                $sesionId = $dataSede['idSesionFisica'];
                $iduser = $dataSede['idUser'];
            } else {
                $sesionId = $dataSede['idSesionVirtual'];
                $iduser = session()->id;
            }

            $descripcion = "Amortización de Servicio: " . $serviceData['razon_social'] . " - " . $serviceData['descripcion'];

            $idMovimiento = $this->generarMovimiento($sesionId, 1, 1, $metodoPago, $monto, $descripcion, 5, 'TICKET - 0001', 1, $fecha_proceso, $nameFile, $iduser);

            $datosAmor = [
                "servicio_id" => $serviceId,
                "movimientoId" => $idMovimiento,
                "registro" => date('Y-m-d H:i:s'),
                "fecha_pago" => $fecha_proceso,
                "metodo_pago_id" => $metodoPago,
                "monto" => $monto,
                "vaucher" => $nameFile,
                "estado" => 1,
                "user_add" => session()->id
            ];

            $amorPago->insert($datosAmor);

            $this->insertPagosServicios($monto, $serviceId, $fecha_proceso);

            $service->db->transComplete();

            if ($service->db->transStatus() === false) {
                throw new \Exception("Error al realizar la operación.");
            }

            return $this->response->setJSON(['status' => 'success', 'message' => 'Amortización guardada correctamente']);
        } catch (\Exception $e) {
            $service->db->transRollback();
            return $this->response->setJSON(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    private function insertPagosServicios($monto, $serviceId, $fecha_proceso)
    {
        $pagosModel = new ServicioPagosModel();
        $serviceModel = new ServicioModel();

        $pendientes = $pagosModel->where('servicio_id', $serviceId)
            ->where('estado', 'pendiente')
            ->orderBy('fecha_programacion', 'ASC')
            ->findAll();

        $montoRestante = $monto;

        foreach ($pendientes as $pago) {
            if ($montoRestante <= 0) break;

            $montoPendienteActual = $pago['monto_pendiente'];
            $montoPagadoActual = $pago['monto_pagado'];

            if ($montoRestante >= $montoPendienteActual) {
                $pagosModel->update($pago['id'], [
                    'monto_pagado' => $montoPagadoActual + $montoPendienteActual,
                    'monto_pendiente' => 0.00,
                    'estado' => 'pagado',
                    'fecha_pago' => date('Y-m-d H:i:s'),
                    'fecha_proceso' => $fecha_proceso,
                    'user_edit' => session()->id
                ]);
                $montoRestante -= $montoPendienteActual;
            } else {
                $pagosModel->update($pago['id'], [
                    'monto_pagado' => $montoPagadoActual + $montoRestante,
                    'monto_pendiente' => $montoPendienteActual - $montoRestante,
                    'estado' => 'pendiente',
                    'user_edit' => session()->id
                ]);
                $montoRestante = 0;
            }
        }

        // Verificar si el servicio ya esta totalmente pagado
        $totalPendiente = $pagosModel->where('servicio_id', $serviceId)
            ->where('estado', 'pendiente')
            ->countAllResults();

        if ($totalPendiente == 0) {
            $serviceModel->update($serviceId, ['estado' => 'pagado']);
        }
    }

    public function getServiceData($id)
    {
        $serviceModel = new ServicioModel();
        $pagosModel = new ServicioPagosModel();
        $amorModel = new AmorPagosServiciosModel();

        $service = $serviceModel->find($id);
        $pagos = $pagosModel->where('servicio_id', $id)->orderBy('fecha_programacion', 'ASC')->findAll();
        $amortizaciones = $amorModel->select('amor_pagos_servicios.*, metodos_pagos.metodo as metodo_nombre')
            ->join('metodos_pagos', 'metodos_pagos.id = amor_pagos_servicios.metodo_pago_id')
            ->where('servicio_id', $id)
            ->where('amor_pagos_servicios.estado', 1)
            ->orderBy('amor_pagos_servicios.id', 'DESC')
            ->findAll();

        return $this->response->setJSON([
            'service' => $service,
            'pagos' => $pagos,
            'amortizaciones' => $amortizaciones
        ]);
    }
}
