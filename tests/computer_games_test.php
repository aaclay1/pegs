<?php
require __DIR__ . '/../engine.php';
function check($st){
  $seen=[]; $cnt=array_fill(0,$st['numSeats'],0);
  foreach($st['pegs'] as $p){ $cnt[$p['s']]++; $k=$p['a']==='T'?"T".$p['i']:$p['a'].$p['s'].'-'.$p['i']; if(isset($seen[$k])) throw new Exception("dup $k"); $seen[$k]=1;
    if($p['a']==='X') throw new Exception('X left'); if(($p['a']==='S'||$p['a']==='H')&&($p['i']<0||$p['i']>4)) throw new Exception('bad idx'); }
  foreach($cnt as $c) if($c!==5) throw new Exception('peg count');
  $total=count($st['draw']); foreach($st['seats'] as $s){ $total+=count($s['hand'])+count($s['played'])+count($s['burn']); }
  $exp=($st['numSeats']===8?4:3)*54; if($total!==$exp) throw new Exception("cards $total vs $exp");
}
$configs=[[2,'solo'],[4,'solo'],[4,'two'],[6,'solo'],[6,'two'],[6,'pairs'],[8,'two'],[8,'pairs'],[8,'solo']];
foreach($configs as [$n,$mode]){
  $turnsTot=0; $burns=0; $wins=[];
  for($g=0;$g<6;$g++){
    $st=pj_new_state(array_fill(0,$n,'bot'),$mode); pj_start_game($st);
    $turns=0;
    while($st['status']==='playing' && $turns<5000){ $err=pj_bot_turn($st,$st['turn']); if($err) throw new Exception("err $err"); check($st); $turns++; if(str_contains(end($st['log']),'burned')) $burns++; }
    if($st['status']!=='finished') throw new Exception("no finish $n $mode");
    $turnsTot+=$turns; $wins[]=$st['winnerTeam'];
  }
  echo "$n $mode avg turns ".round($turnsTot/6)." burns $burns winners ".implode(',',$wins)."\n";
}
