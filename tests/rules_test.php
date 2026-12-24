<?php
require __DIR__ . '/../engine.php';
function ok($c,$m){ echo ($c?"PASS ":"FAIL ").$m."\n"; }
$st=pj_new_state(['human','human','human','human'],'two'); pj_start_game($st);
$L=pj_track_len($st); $s0=pj_start_t($st,0); $h0=pj_home_t($st,0);
// peg 0 out
$p=pj_out($st,$st['pegs'],0); ok($p[0]['a']==='T'&&$p[0]['i']===$s0,'out to start exit');
$st['pegs']=$p;
// 8 back from start exit: progress L-8
$p=pj_backward($st,$st['pegs'],0,8); ok(pj_progress($st,0,$p[0]['i'])===$L-8,'8 back');
$st['pegs']=$p;
$q=pj_forward($st,$st['pegs'],0,4); ok($q[0]['a']==='H'&&$q[0]['i']===0,'forward 4 enters home 1');
$q=pj_forward($st,$st['pegs'],0,8); ok($q[0]['a']==='H'&&$q[0]['i']===4,'forward 8 enters home 5');
$q=pj_forward($st,$st['pegs'],0,9); ok($q===null,'forward 9 overshoots home -> illegal');
$q=pj_forward($st,$st['pegs'],0,3); ok($q[0]['a']==='T'&&$q[0]['i']===$h0,'forward 3 to home entrance');
// own peg blocking
$st2=$st; $st2['pegs'][1]=['s'=>0,'a'=>'T','i'=>($st['pegs'][0]['i']+2)%$L];
ok(pj_forward($st2,$st2['pegs'],0,4)===null,'cannot pass own peg');
ok(pj_forward($st2,$st2['pegs'],0,2)===null,'cannot land on own peg');
// partner (seat 2) peg landed on -> to seat 2 home entrance
$st3=$st; $t=($st['pegs'][0]['i']+2)%$L; $st3['pegs'][10]=['s'=>2,'a'=>'T','i'=>$t];
$q=pj_forward($st3,$st3['pegs'],0,2); ok($q[10]['i']===pj_home_t($st,2)&&$q[0]['i']===$t,'partner bumped to their home entrance');
// opponent (seat 1) -> start
$st4=$st; $st4['pegs'][5]=['s'=>1,'a'=>'T','i'=>$t];
$q=pj_forward($st4,$st4['pegs'],0,2); ok($q[5]['a']==='S','opponent bumped to start');
// pass opponent fine
$q=pj_forward($st4,$st4['pegs'],0,3); ok($q!==null && $q[5]['a']==='T','can pass opponent');
// partner sitting at its own home entrance cannot be landed on by teammate
$st5=$st; $st5['pegs'][0]=['s'=>0,'a'=>'T','i'=>(pj_home_t($st,2)-2+$L)%$L]; $st5['pegs'][10]=['s'=>2,'a'=>'T','i'=>pj_home_t($st,2)];
ok(pj_forward($st5,$st5['pegs'],0,2)===null,'teammate cannot land on partner at partner home entrance');
// joker: own start peg onto opponent
$st6=$st; $st6['pegs'][5]=['s'=>1,'a'=>'T','i'=>40];
$q=pj_joker($st6,$st6['pegs'],1,5); ok($q[1]['a']==='T'&&$q[1]['i']===40&&$q[5]['a']==='S','joker from start onto opponent');
// joker onto partner -> partner home entrance
$st6['pegs'][10]=['s'=>2,'a'=>'T','i'=>50];
$q=pj_joker($st6,$st6['pegs'],1,10); ok($q[1]['i']===50&&$q[10]['i']===pj_home_t($st,2),'joker onto partner');
// 9 needs two pegs
$st7=$st; foreach($st7['pegs'] as $i=>$pp) if($pp['s']!=0||$i!=0) $st7['pegs'][$i]['a']=$pp['a']; 
$moves=pj_legal_moves($st7,0,'9H'); $one=true; foreach($moves as $m) if(count($m['move']['steps'])<2) $one=false; ok($one,'9 always two pegs');
// with only one track peg and partner none: 9 has no move
$st8=pj_new_state(['human','human'],'solo'); pj_start_game($st8); $st8['pegs'][0]=['s'=>0,'a'=>'T','i'=>pj_start_t($st8,0)];
ok(!pj_has_move($st8,0,'9H'),'9 unplayable with one movable peg');
ok(pj_has_move($st8,0,'7H'),'7 playable single peg');
// burn 5 -> out
$st8['pegs'][0]['i']=pj_start_t($st8,0)+3; $st8['turn']=0;
for($i=0;$i<4;$i++){ $st8['turn']=0; $st8['seats'][0]['hand']=['9H','9D','9C','9S','9H','9D','9C']; $e=pj_burn($st8,0,0); if($e) echo $e,"\n";} 
$before=count(array_filter($st8['pegs'],fn($p)=>$p['s']===0&&$p['a']==='S'));
$st8['turn']=0; $st8['seats'][0]['hand']=['9H','9D','9C','9S','9H','9D','9C']; $e=pj_burn($st8,0,0);
$after=count(array_filter($st8['pegs'],fn($p)=>$p['s']===0&&$p['a']==='S'));
ok($e===null && $after===$before-1 && count($st8['seats'][0]['burn'])===0,'5th burn brings peg out');
echo implode("\n",$st8['log']),"\n";
