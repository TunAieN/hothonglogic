import {useGetIdentity} from '@refinedev/core';
import {useQuery} from '@tanstack/react-query';
import {useEffect,useState} from 'react';
import type {User} from '../../shared/types';
import {canLookup,fetchLookup,lookupIdentity} from './lookupApi';

export function useLookup(term:string,group='all',page=1,first=5,delay=0){
 const {data:user}=useGetIdentity<User>();const identity=lookupIdentity(user);
 const [settled,setSettled]=useState(term);
 useEffect(()=>{const timer=setTimeout(()=>setSettled(term),delay);return()=>clearTimeout(timer);},[term,delay]);
 const valid=term.trim()==='' || term.trim().length>=2 || /^\d$/.test(term.trim());
 const result=useQuery({queryKey:['operations-lookup',identity,term,group,page,first],queryFn:({signal})=>fetchLookup(term,group,page,first,signal),enabled:canLookup(user)&&valid&&(delay===0||term===settled),staleTime:15000,retry:false});
 return {...result,data:(delay===0||term===settled)&&valid?result.data:undefined,allowed:canLookup(user),identity,debouncing:delay>0&&term!==settled};
}
