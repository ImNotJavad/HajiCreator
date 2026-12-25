@extends('errors.layout')

@section('code', '403')
@section('title', 'دسترسی مجاز نیست')
@section('heading', 'دسترسی مجاز نیست')
@section('message', (isset($exception) && $exception->getMessage() !== '') ? $exception->getMessage() : 'حساب کاربری شما مجوز مشاهده یا انجام این عملیات را ندارد.')
