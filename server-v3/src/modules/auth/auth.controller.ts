import { Controller, Post, Body, Req, Res, HttpCode } from '@nestjs/common';
import { Request, Response } from 'express';
import { AuthService, HttpFail } from './auth.service';
import { LoginDto } from './dto/login.dto';
import { RegisterDto } from './dto/register.dto';

@Controller()
export class AuthController {
  constructor(private readonly auth: AuthService) {}

  @Post('login')
  async login(@Body() body: LoginDto, @Req() req: Request, @Res() res: Response) {
    const result = await this.auth.login(body, req.headers as Record<string, string | undefined>);
    return respond(res, result);
  }

  @Post('register')
  async register(@Body() body: RegisterDto, @Req() req: Request, @Res() res: Response) {
    const result = await this.auth.register(body, req.headers as Record<string, string | undefined>);
    return respond(res, result);
  }

  @Post('logout')
  async logout(@Body() body: Record<string, unknown>, @Req() req: Request, @Res() res: Response) {
    const result = await this.auth.logout(req.headers as Record<string, string | undefined>, body || {});
    return respond(res, result);
  }
}

/** 统一写出响应：HttpFail 带对应状态码（429 限流时附加 Retry-After 头）；其余 200 */
function respond(res: Response, result: unknown) {
  if (result instanceof HttpFail) {
    if (result.retryAfterSec !== undefined && result.retryAfterSec > 0) {
      // Retry-After：整数秒，至少 1
      res.setHeader('Retry-After', String(Math.max(1, Math.ceil(result.retryAfterSec))));
    }
    return res.status(result.httpStatus).json({ code: result.code, message: result.message });
  }
  return res.json(result);
}