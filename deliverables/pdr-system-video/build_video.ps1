$ErrorActionPreference = 'Stop'
$base = (Get-Location).Path
$outDir = Join-Path $base 'deliverables\pdr-system-video'
$deckPath = Join-Path $outDir 'Pio-De-Roda-System-Overview.pptx'
$videoPath = Join-Path $outDir 'Pio-De-Roda-System-Overview.mp4'
$logoPath = Join-Path $base 'customer\pioderodalogo.jpg'
$pp = New-Object -ComObject PowerPoint.Application
$pp.Visible = -1; $pp.WindowState = 2
$pres = $pp.Presentations.Add()
$pres.PageSetup.SlideSize = 16
$pres.PageSetup.SlideWidth = 960
$pres.PageSetup.SlideHeight = 540
$maroon = 0x08085b
$red = 0x14148c
$cream = 0xDDECF6
$paper = 0xEEF6FB
$gold = 0x2E86B8
$goldLight = 0x4EA8D9
$ink = 0x0E0E2A
$muted = 0x4C4C6B
$white = 0xFFFFFF
$green = 0x526F5F
$gray = 0xC9D7E3
$script:W = 960
$script:H = 540
function Add-Shape($s,[int]$type,[double]$x,[double]$y,[double]$w,[double]$h,[int]$fill,[int]$line= -1) {
  $sh = $s.Shapes.AddShape($type,$x,$y,$w,$h)
  $sh.Fill.ForeColor.RGB = $fill
  if ($line -lt 0) { $sh.Line.Visible = 0 } else { $sh.Line.ForeColor.RGB = $line; $sh.Line.Weight = 1.2 }
  return $sh
}
function Add-Text($s,[string]$text,[double]$x,[double]$y,[double]$w,[double]$h,[double]$size,[int]$color,[string]$font='Arial',[bool]$bold=$false,[int]$align=1) {
  $sh = $s.Shapes.AddTextbox(1,$x,$y,$w,$h)
  $sh.TextFrame.MarginLeft = 0; $sh.TextFrame.MarginRight = 0; $sh.TextFrame.MarginTop = 0; $sh.TextFrame.MarginBottom = 0
  $sh.TextFrame.WordWrap = -1
  $sh.TextFrame.TextRange.Text = $text
  $tr = $sh.TextFrame.TextRange
  $tr.Font.Name = $font; $tr.Font.Size = $size; $tr.Font.Bold = $bold; $tr.Font.Color.RGB = $color
  $tr.ParagraphFormat.Alignment = $align
  $sh.TextFrame.VerticalAnchor = 3
  return $sh
}
function Add-Base($bg,$label,$num) {
  $s = $pres.Slides.Add($pres.Slides.Count+1,12)
  $s.FollowMasterBackground = 0
  $s.Background.Fill.ForeColor.RGB = $bg
  $dark = ($bg -eq $maroon)
  $labelColor = if ($dark) { $goldLight } else { $gold }
  $textColor = if ($dark) { $paper } else { $ink }
  Add-Text $s 'PIO DE RODA  /  RESERVATION SYSTEM' 52 28 470 20 10 $labelColor 'Arial' $true 1 | Out-Null
  Add-Text $s ('0' + $num + '  /  08') 850 28 58 20 10 $labelColor 'Arial' $true 3 | Out-Null
  Add-Shape $s 1 52 60 856 1 $labelColor | Out-Null
  return $s
}
function Add-Pill($s,$label,$x,$y,$w,$fill,$fg) {
  Add-Shape $s 5 $x $y $w 30 $fill | Out-Null
  Add-Text $s $label ($x+8) ($y+2) ($w-16) 26 11 $fg 'Arial' $true 2 | Out-Null
}
function Add-Card($s,$x,$y,$w,$h,$title,$body,$accent=$gold) {
  Add-Shape $s 5 $x $y $w $h $paper | Out-Null
  Add-Shape $s 1 ($x+18) ($y+18) 38 4 $accent | Out-Null
  Add-Text $s $title ($x+18) ($y+34) ($w-36) 34 19 $ink 'Georgia' $true 1 | Out-Null
  Add-Text $s $body ($x+18) ($y+76) ($w-36) ($h-88) 13 $muted 'Arial' $false 1 | Out-Null
}
# 1 — opening identity
$s = Add-Base $maroon 'TITLE' 1
Add-Text $s "A warmer welcome.`nA clearer way to book." 54 118 510 150 34 $paper 'Georgia' $true 1 | Out-Null
Add-Text $s 'The Pio De Roda Cafe & Restaurant reservation system' 57 294 475 50 17 $goldLight 'Arial' $false 1 | Out-Null
Add-Shape $s 9 624 105 246 246 $cream | Out-Null
$s.Shapes.AddPicture($logoPath,0,-1,652,133,190,190) | Out-Null
Add-Text $s 'Reservations • Events • Guest care' 600 388 300 26 13 $paper 'Arial' $false 2 | Out-Null
# 2 — customer journey
$s = Add-Base $paper 'THE CUSTOMER JOURNEY' 2
Add-Text $s 'One simple path from idea to occasion.' 52 88 770 48 27 $ink 'Georgia' $true 1 | Out-Null
Add-Text $s 'Customers can explore services, send a request, and follow the booking from one place.' 54 143 820 28 14 $muted | Out-Null
$xs = @(54, 350, 646); $titles = @('Choose a service','Send a request','Stay in the loop'); $bodies = @('Dine-in, catering, venue rentals, booths and event packages.','Select the details, date and time, then submit a reservation request.','Use a Reservation ID and PIN to check the booking and its latest status.')
for ($i=0; $i -lt 3; $i++) {
 Add-Card $s $xs[$i] 220 260 200 $titles[$i] $bodies[$i] @($gold,$red,$green)[$i]
 Add-Shape $s 9 ($xs[$i]+18) 236 28 28 @($gold,$red,$green)[$i] | Out-Null
 Add-Text $s ('0'+($i+1)) ($xs[$i]+18) 238 28 24 11 $white 'Arial' $true 2 | Out-Null
}
# 3 — availability
$s = Add-Base $cream 'SMART SCHEDULING' 3
Add-Text $s 'Availability that reflects the real schedule.' 52 88 790 50 27 $ink 'Georgia' $true | Out-Null
Add-Text $s 'A shared capacity check keeps the calendar, time picker and request submission aligned.' 54 143 790 30 14 $muted | Out-Null
Add-Shape $s 5 56 210 350 235 $paper | Out-Null
Add-Text $s 'MONTH VIEW' 78 226 130 20 10 $gold 'Arial' $true | Out-Null
Add-Text $s 'M   T   W   T   F   S   S' 78 260 290 22 12 $muted 'Arial' $true | Out-Null
for ($i=0; $i -lt 14; $i++) {
 $col = $i % 7; $row = [math]::Floor($i/7); $cx=78+$col*40; $cy=295+$row*42
 $fc = if (@(2,4,9,12) -contains $i) { 0xE2F2E4 } elseif (@(5,10) -contains $i) { 0xE2E3F2 } else { 0xFFFFFF }
 Add-Shape $s 9 $cx $cy 29 29 $fc | Out-Null
 Add-Text $s ([string]($i+1)) $cx ($cy+2) 29 24 10 $ink 'Arial' $false 2 | Out-Null
}
Add-Pill $s 'OPEN' 80 390 70 0xE2F2E4 $green
Add-Pill $s 'FULL' 162 390 70 0xE2E3F2 $red
Add-Text $s 'Capacity accounts for confirmed bookings and service-specific limits, including duration, daily caps and concurrent bookings.' 470 235 388 110 18 $ink 'Georgia' $false | Out-Null
Add-Text $s 'Requests are checked again when submitted.' 470 360 340 30 13 $gold 'Arial' $true | Out-Null
# 4 — booking status
$s = Add-Base $paper 'BOOKING STATUS' 4
Add-Text $s 'The details stay within reach.' 52 88 700 52 28 $ink 'Georgia' $true | Out-Null
Add-Text $s 'Customers verify with their Reservation ID and six-digit Booking PIN.' 54 145 700 26 14 $muted | Out-Null
Add-Shape $s 5 56 205 420 215 0xFFFFFF | Out-Null
Add-Text $s 'BOOKING STATUS' 82 225 180 22 11 $gold 'Arial' $true | Out-Null
Add-Text $s 'Reservation ID' 82 267 150 18 10 $muted | Out-Null
Add-Shape $s 5 82 289 252 34 $paper $gray | Out-Null
Add-Text $s 'PDR-••••-••••' 94 291 210 28 12 $muted | Out-Null
Add-Text $s 'Booking PIN' 82 335 150 18 10 $muted | Out-Null
Add-Shape $s 5 82 357 252 34 $paper $gray | Out-Null
Add-Text $s '••••••' 94 359 210 28 12 $muted | Out-Null
Add-Pill $s 'CHECK BOOKING STATUS' 82 405 180 $maroon $paper
Add-Text $s 'View booking status, payment summary and next steps. Eligible Pending or Confirmed bookings can request a change or cancellation under the system rules.' 520 235 335 110 18 $ink 'Georgia' $false | Out-Null
Add-Text $s 'Completed guests can submit a review.' 520 365 320 28 13 $gold 'Arial' $true | Out-Null
# 5 — payments
$s = Add-Base $cream 'PAYMENTS WITH A HUMAN CHECK' 5
Add-Text $s 'Every proof is reviewed by staff.' 52 88 700 50 28 $ink 'Georgia' $true | Out-Null
Add-Text $s 'The payment flow is designed for a clear handoff, with the amount and booking kept together.' 54 143 790 28 14 $muted | Out-Null
$steps = @(@('01','Pay','GCash QR payment'),@('02','Submit','Reference + receipt image'),@('03','Review','Staff verify before recording'))
for ($i=0;$i -lt 3;$i++) {
 $x=56+$i*294
 Add-Shape $s 5 $x 234 260 150 $paper | Out-Null
 Add-Shape $s 9 ($x+19) 253 38 38 @($gold,$red,$green)[$i] | Out-Null
 Add-Text $s $steps[$i][0] ($x+19) 257 38 28 11 $white 'Arial' $true 2 | Out-Null
 Add-Text $s $steps[$i][1] ($x+72) 250 165 30 19 $ink 'Georgia' $true | Out-Null
 Add-Text $s $steps[$i][2] ($x+20) 312 220 48 13 $muted 'Arial' $false 1 | Out-Null
}
Add-Pill $s 'DEMO MODE IS ON — DO NOT SEND REAL MONEY' 56 414 380 0xF3DFC0 $red
Add-Text $s 'The current project configuration explicitly marks the GCash setup as demo mode.' 470 416 390 42 12 $muted 'Arial' $false | Out-Null
# 6 — operations
$s = Add-Base $maroon 'STAFF OPERATIONS' 6
Add-Text $s 'A single workspace for daily operations.' 52 88 790 48 27 $paper 'Georgia' $true | Out-Null
Add-Text $s 'Staff can manage the work behind each customer booking.' 54 143 720 28 14 $textLight | Out-Null
$nav = @('Dashboard','Reservations','Calendar','Payments','Reports')
Add-Shape $s 5 56 214 260 252 0xFFFFFF | Out-Null
Add-Text $s 'PIO DE RODA' 76 230 210 22 14 $maroon 'Georgia' $true | Out-Null
for ($i=0;$i -lt $nav.Count;$i++) {
 $yy=268+$i*34
 $fill=if($i -eq 1){$cream}else{0xFFFFFF}
 Add-Shape $s 5 72 $yy 225 27 $fill | Out-Null
 Add-Text $s $nav[$i] 86 ($yy+2) 190 23 11 $(if($i -eq 1){$red}else{$muted}) 'Arial' ($i -eq 1) | Out-Null
}
Add-Shape $s 5 350 214 550 252 0xFBF6EE | Out-Null
Add-Text $s 'TODAY AT A GLANCE' 378 232 270 20 11 $gold 'Arial' $true | Out-Null
Add-Card $s 376 266 155 104 'Bookings' 'Reservation list' $red
Add-Card $s 548 266 155 104 'Schedule' 'Calendar + blackouts' $gold
Add-Card $s 720 266 155 104 'Payments' 'Ledger + proof review' $green
Add-Text $s 'Events • Customers • Services • History • Audit' 378 395 475 24 13 $muted 'Arial' $true | Out-Null
# 7 — roles and controls
$s = Add-Base $paper 'CLEAR ACCESS BY ROLE' 7
Add-Text $s 'The right access for the right work.' 52 88 720 50 28 $ink 'Georgia' $true | Out-Null
Add-Text $s 'Three roles keep routine work clear while protecting administrative controls.' 54 145 790 28 14 $muted | Out-Null
Add-Card $s 56 226 260 175 'Administrator' 'Full access, including staff accounts, service catalog and audit log.' $red
Add-Card $s 350 226 260 175 'Staff' 'Daily operations: bookings, calendar, payments, reviews and reports.' $gold
Add-Card $s 644 226 260 175 'Viewer' 'Read-only access to pages and reports.' $green
Add-Text $s 'Unknown role values fall back to the lowest privilege.' 56 431 600 25 12 $gold 'Arial' $true | Out-Null
# 8 — close
$s = Add-Base $maroon 'CLOSING' 8
Add-Shape $s 9 85 156 218 218 $cream | Out-Null
$s.Shapes.AddPicture($logoPath,0,-1,104,175,180,180) | Out-Null
Add-Text $s "More time for the moments`nthat matter." 363 170 530 110 32 $paper 'Georgia' $true 1 | Out-Null
Add-Text $s 'Pio De Roda Cafe & Restaurant\nReservation and event booking system' 366 306 500 54 15 $goldLight 'Arial' $false 1 | Out-Null
Add-Text $s 'Dine-in  •  Catering  •  Events' 366 393 460 24 13 $paper 'Arial' $false 1 | Out-Null
$pres.SaveAs($deckPath,24)
$pres.CreateVideo($videoPath,$true,6,1080,30,85)
$deadline=(Get-Date).AddMinutes(8)
while ($pres.IsCreatingVideo -and (Get-Date) -lt $deadline) { Start-Sleep -Seconds 3 }
if ($pres.IsCreatingVideo) { throw 'PowerPoint video export did not finish within eight minutes.' }
$pres.Close(); $pp.Quit()
[System.Runtime.InteropServices.Marshal]::ReleaseComObject($pres) | Out-Null
[System.Runtime.InteropServices.Marshal]::ReleaseComObject($pp) | Out-Null
Get-Item $deckPath,$videoPath | Select-Object FullName,Length


