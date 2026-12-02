<?php
// Endpoint penerimaan hasil OCR dari Pina. Set environment variable PINA_OCR_WEBHOOK_TOKEN.
require_once 'config/database.php';
$expected=getenv('PINA_OCR_WEBHOOK_TOKEN') ?: '';
$provided=$_SERVER['HTTP_AUTHORIZATION']??'';
if($expected==='' || !hash_equals('Bearer '.$expected,$provided)){http_response_code(401);exit('Unauthorized');}
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('Method not allowed');}
$raw=file_get_contents('php://input');$data=json_decode($raw,true);
if(!is_array($data) || empty($data['note_id']) || !isset($data['extracted'])){http_response_code(400);exit('Payload harus berisi note_id dan extracted.');}
$noteId=(int)$data['note_id'];$extracted=json_encode($data['extracted'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
try{$pdo->beginTransaction();$s=$pdo->prepare("SELECT id FROM client_notes WHERE id=? FOR UPDATE");$s->execute([$noteId]);if(!$s->fetch())throw new RuntimeException('Nota tidak ditemukan.');
$pdo->prepare("INSERT INTO ocr_results(client_note_id,provider,status,extracted_json,raw_payload) VALUES(?,'Pina','received',?,?)")->execute([$noteId,$extracted,$raw]);
$pdo->prepare("UPDATE client_notes SET ocr_provider='Pina',ocr_status='received',ocr_payload=?,status=IF(status='draft','ocr_received',status) WHERE id=?")->execute([$extracted,$noteId]);$pdo->commit();http_response_code(202);header('Content-Type: application/json');echo json_encode(['ok'=>true,'note_id'=>$noteId]);}
catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();http_response_code(422);header('Content-Type: application/json');echo json_encode(['ok'=>false,'error'=>'Data hasil pembacaan nota belum dapat diproses. Silakan periksa kembali atau hubungi pengelola sistem.']);}
