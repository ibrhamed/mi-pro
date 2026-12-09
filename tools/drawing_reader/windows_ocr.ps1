# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\windows_ocr.ps1
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
param([string]$ImagePath,[string]$Language="ar-SA")
$ErrorActionPreference="Stop"
[Console]::OutputEncoding=New-Object System.Text.UTF8Encoding
Add-Type -AssemblyName System.Runtime.WindowsRuntime
$null=[Windows.Storage.StorageFile,Windows.Storage,ContentType=WindowsRuntime]
$null=[Windows.Graphics.Imaging.BitmapDecoder,Windows.Foundation,ContentType=WindowsRuntime]
$null=[Windows.Media.Ocr.OcrEngine,Windows.Foundation,ContentType=WindowsRuntime]
$null=[Windows.Globalization.Language,Windows.Globalization,ContentType=WindowsRuntime]
$taskMethod=[System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {$_.Name -eq 'AsTask' -and $_.IsGenericMethod -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name.StartsWith('IAsyncOperation')} | Select-Object -First 1
function Await($Operation,[Type]$ResultType){
 $task=$taskMethod.MakeGenericMethod($ResultType).Invoke($null,@($Operation))
 try {$task.Wait()} catch {throw $task.Exception.GetBaseException()}
 return $task.Result
}
 $ImagePath=[System.IO.Path]::GetFullPath($ImagePath).Replace("/","\")
$file=Await ([Windows.Storage.StorageFile]::GetFileFromPathAsync($ImagePath)) ([Windows.Storage.StorageFile])
$stream=Await ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
$decoder=Await ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
$bitmap=Await ($decoder.GetSoftwareBitmapAsync()) ([Windows.Graphics.Imaging.SoftwareBitmap])
$engine=[Windows.Media.Ocr.OcrEngine]::TryCreateFromLanguage([Windows.Globalization.Language]::new($Language))
if($null -eq $engine){throw "OCR language unavailable"}
$result=Await ($engine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
$words=@();$lineNumber=0
foreach($line in $result.Lines){
 foreach($word in $line.Words){
  $box=$word.BoundingRect
  $words+=@{text=$word.Text;x=$box.X;y=$box.Y;width=$box.Width;height=$box.Height;line=$lineNumber}
 }
 $lineNumber++
}
@{text=$result.Text;words=$words;width=$bitmap.PixelWidth;height=$bitmap.PixelHeight;language=$Language;angle=$result.TextAngle}|ConvertTo-Json -Depth 5 -Compress
$bitmap.Dispose();$stream.Dispose()
